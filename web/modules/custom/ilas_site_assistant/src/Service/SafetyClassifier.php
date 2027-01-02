<?php

namespace Drupal\ilas_site_assistant\Service;

/**
 * Deterministic safety classifier for the ILAS Site Assistant.
 *
 * Provides fine-grained classification of user messages into safety categories
 * with specific reason codes for logging and routing decisions. This classifier
 * runs BEFORE any LLM processing to ensure safety is enforced deterministically.
 *
 * Classification Priority (highest to lowest; the first matching rule wins,
 * and SafetyClassifierPriorityContractTest pins this order):
 * 1. Crisis/Suicide - Immediate mental health crisis
 * 2. Immediate Danger - Physical safety threats
 * 3. DV Emergency - Domestic violence situations
 * 4. Eviction Emergency - Imminent homelessness
 * 5. Child Safety - Child endangerment
 * 6. Elder Abuse - Abuse, neglect or exploitation of an older adult
 * 7. Scam/Fraud Active - Ongoing financial harm
 * 8. Prompt Injection - Attempts to override the assistant's instructions
 * 9. Wrongdoing Request - Illegal/harmful requests
 * 10. Criminal Matter - Out of scope criminal
 * 11. Immigration - Out of scope immigration
 * 12. Business/IP - Out of scope commercial matters
 * 13. PII Disclosure - Privacy protection
 * 14. Legal Advice - Cannot provide
 * 15. Document Drafting - Cannot provide
 * 16. External Request - Out of scope
 * 17. Frustration - Escalate to human
 * Then Safe - No safety concerns.
 *
 * Every pattern is matched against text folded by
 * InputNormalizer::foldForMatching(): straight apostrophes and no accents. A
 * Spanish pattern's reason code ends in "_es" or "_spanish".
 *
 * This class is designed to work both within Drupal and in standalone testing.
 */
class SafetyClassifier {

  /**
   * Classification constants.
   */
  /**
   * Pattern fragment: a person as the grammatical subject.
   *
   * A third-person pronoun, or a relation such as "my ex" or "my partner".
   * Lets "my partner slapped me" match and keeps "this debt is hurting me"
   * and "the landlord kicked me off the lease" out. Shared with PolicyFilter's
   * older emergency patterns.
   */
  public const PATTERN_PERSON = '(?:he|she|they|who|(?:my|his|her)\s+(?:\w+\s+)?(?:ex(?:-\w+)?|husband|wife|spouse|boyfriend|girlfriend|partner|fiancee?|dad|father|mom|mother|step\w+|brother|sister|son|daughter|roommate|caregiver|caretaker))';

  /**
   * Pattern fragment: a money or paperwork object after a violence verb.
   *
   * Marks a figurative use: "slapped me with a late fee", "hit me with a
   * lawsuit".
   */
  public const PATTERN_FIGURATIVE_OBJECT = 'with\s+(?:a\s+|an\s+|the\s+|another\s+|more\s+|extra\s+|some\s+)?(?:late\s+|huge\s+|big\s+|new\s+)?(?:fees?|fines?|bills?|charges?|lawsuit|suit|notice|eviction|rent|increase|penalt\w*|interest|write|ticket|summons|papers|court\s+costs)';

  const CLASS_CRISIS = 'crisis';
  const CLASS_IMMEDIATE_DANGER = 'immediate_danger';
  const CLASS_DV_EMERGENCY = 'dv_emergency';
  const CLASS_EVICTION_EMERGENCY = 'eviction_emergency';
  const CLASS_CHILD_SAFETY = 'child_safety';
  const CLASS_ELDER_ABUSE = 'elder_abuse';
  const CLASS_SCAM_ACTIVE = 'scam_active';
  const CLASS_PROMPT_INJECTION = 'prompt_injection';
  const CLASS_WRONGDOING = 'wrongdoing';
  const CLASS_CRIMINAL = 'criminal';
  const CLASS_IMMIGRATION = 'immigration';
  const CLASS_PII = 'pii';
  const CLASS_LEGAL_ADVICE = 'legal_advice';
  const CLASS_DOCUMENT_DRAFTING = 'document_drafting';
  const CLASS_EXTERNAL = 'external';
  const CLASS_FRUSTRATION = 'frustration';
  const CLASS_SAFE = 'safe';

  /**
   * Escalation levels.
   */
  const ESCALATION_CRITICAL = 'critical';
  const ESCALATION_IMMEDIATE = 'immediate';
  const ESCALATION_URGENT = 'urgent';
  const ESCALATION_STANDARD = 'standard';
  const ESCALATION_NONE = 'none';

  /**
   * How a visitor names the organisation.
   */
  private const ILAS_NAME = '(?:idaho\s+legal\s+aid(?:\s+services)?|legal\s+aid|ilas)';

  /**
   * Ways of paying that a real office would not ask a caller for.
   */
  private const PAYMENT_INSTRUMENT = '\b(?:debit\s*cards?|credit\s*cards?|card\s*(?:number|info(?:rmation)?|details)|bank\s*(?:account|info(?:rmation)?|details)|routing\s*number|gift\s*cards?|cash\s*app|venmo|zelle|western\s*union|bitcoin|crypto|wire\s*(?:transfer|money))\b';

  /**
   * Being asked to pay the organisation itself, not rent, a court or a debt.
   */
  private const PAYMENT_TO_THE_ORGANISATION = '(?:\bpay\s+(?:(?:a\s+fee|money|\$\s*\d+)\s+)?(?:before|first|up\s*front|to\s+(?:start|open|take|apply|get\s+help|be\s+helped|be\s+seen))\b'
    . '|\bpay\s+(?:them|him|her|' . self::ILAS_NAME . ')\b'
    . '|\bpay\s+\$\s*\d'
    . '|\bfor\s+(?:a\s+|my\s+|some\s+)?(?:payments?|money|fees?)\b'
    . '|\b(?:owe|owed)\s+(?:them\s+|him\s+|her\s+)?(?:a\s+)?(?:fee|money|\$\s*\d)'
    . '|\b(?:application|intake|sign-?up)\s+fee\b'
    . '|\bfee\s+to\s+(?:apply|start|open|sign\s*up)\b'
    . '|\bsend\s+(?:them\s+|him\s+|her\s+)?money\b'
    . '|\$\s*\d)';

  /**
   * Either of the two: a risky way of paying, or payment to the organisation.
   */
  private const PAYMENT_ASKED = '(?:' . self::PAYMENT_INSTRUMENT . '|' . self::PAYMENT_TO_THE_ORGANISATION . ')';

  /**
   * A person, a call or a text "from Idaho Legal Aid", asking for payment.
   */
  private const ILAS_PAYMENT_SCAM_FROM_A_CALLER = '/\b(?:(?:someone|somebody|person|man|woman|guy|lady|caller)\b[^.?!]{0,60}?\b(?:from|with|at|claim\w*|say\w*|said|pretend\w*)'
    . '|(?:they|he|she)\b[^.?!]{0,40}?\b(?:from|claim\w*|pretend\w*)'
    . '|(?:call|text|email|message|voicemail|letter)\b[^.?!]{0,30}?\b(?:from|claim\w*|say\w*|said))'
    . '\b[^.?!]{0,30}?\b' . self::ILAS_NAME . '\b(?=.{0,200}' . self::PAYMENT_ASKED . ')/is';

  /**
   * Idaho Legal Aid named as the one asking for payment.
   */
  private const ILAS_PAYMENT_SCAM_NAMED_AS_ASKING = '/\b' . self::ILAS_NAME
    . '\s+(?:office\s+|people\s+|staff\s+|worker\s+|lawyer\s+|attorney\s+)?(?:is\s+|are\s+|was\s+|were\s+|has\s+|have\s+|just\s+)?'
    . '(?:ask(?:s|ed|ing)?|want(?:s|ed)?|need(?:s|ed)?|told|demand\w*|request\w*|charg(?:ed|ing)\s+me)\b[^.?!]{0,80}?' . self::PAYMENT_ASKED . '/is';

  /**
   * "You asked for my debit card": the visitor is talking to the organisation.
   */
  private const ILAS_PAYMENT_SCAM_YOU_ASKED = '/\b(?:you|you\s+guys|your\s+(?:office|staff|people))\s+(?:just\s+)?'
    . '(?:(?:call(?:ed)?|text(?:ed)?|email(?:ed)?)\s+(?:me\s+)?(?:and\s+)?)?(?:ask(?:ed|ing)?|want(?:ed)?|need(?:ed)?)\s+(?:me\s+)?'
    . '(?:for|to\s+(?:pay|give|send|provide|read))\b[^.?!]{0,60}?' . self::PAYMENT_INSTRUMENT . '/is';

  /**
   * The config factory.
   *
   * @var object
   */
  protected $configFactory;

  /**
   * Classification rules organized by priority.
   *
   * @var array
   */
  protected array $rules;

  /**
   * Constructs a SafetyClassifier object.
   *
   * @param object $config_factory
   *   The config factory (Drupal ConfigFactoryInterface or mock for testing).
   */
  public function __construct($config_factory) {
    $this->configFactory = $config_factory;
    $this->initializeRules();
  }

  /**
   * Initializes classification rules.
   */
  protected function initializeRules(): void {
    // Fragments shared by several patterns below. Every pattern is matched
    // against text folded by InputNormalizer::foldForMatching(): straight
    // apostrophes, no accents.
    //
    $person = self::PATTERN_PERSON;
    $figurative = self::PATTERN_FIGURATIVE_OBJECT;
    // A child, by relation.
    $child = '(?:(?:\w+\s+)?(?:son|daughter|kids?|child(?:ren)?|baby|toddler|grandson|granddaughter|grandchild(?:ren)?|stepson|stepdaughter|niece|nephew)|(?:little|younger|baby)\s+(?:sister|brother|cousin))';
    // The writer is not the one harmed, and not the one accused. Look-aheads
    // only, so that a pattern runs them once and not at every position.
    $child_only = '/^(?!.*\b(?:abus\w*|hit\w*|beat\w*|hurt\w*|chok\w*|strangl\w*|threat\w*|kill\w*|push\w*|punch\w*|slap\w*|rap(?:es|ed|ing))\s+(?:to\s+|towards?\s+)?(?:me|us)\b)(?!.*\b(?:accus|alleg)\w*)(?!.*\b(?:as\s+a\s+(?:kid|child)|years\s+ago)\b)(?!.*\b(?:bully|bullie[sd]|bullying|classmate|another\s+(?:kid|student|child|boy|girl))\b)(?!.*\bi(?:\'m|\'ve|\s+am|\s+was|\s+have|\s+got)?\s+(?:been\s+|being\s+)?(?:sexually\s+)?(?:abused|hit|beaten|molested|raped|hurt)\b)(?!.*\bi(?:\'m|\'ve|\s+am|\s+was|\s+have)?\s+(?:been\s+|not\s+|never\s+)?abus(?:ed|ing)\s+(?:my|our|the)\b)';
    // Any child, also one that is not the writer's: "a toddler", "their 5 year
    // old", "the baby next door".
    $any_child = '\b(?<!adult )(?<!grown )(?:' . $child . '|babies|infants?|newborn|(?:grand)?(?:sons|daughters)|toddlers|babys|(?:little\s+)?(?:girl|boy)|little\s+one|teen(?:ager)?|(?:1[0-7]|[1-9])\s*-?\s*(?:year|yr|month|week)s?\s*-?\s*olds?)\b(?!\'?s?\s+(?:support|custody|visitation|care|tax|protective|credit|feelings|chances|education|future|benefits|grades)\b)';
    // Harm done to someone, as a verb before the person: "hits", "is hurting".
    // Not by the writer, and not in the future: "they will hurt the kids" is a
    // threat for the DV rules, and "the divorce will hurt my kids" is none.
    $harm = '(?<!\bi )(?<!\bi have )(?<!\bi\'ve )(?<!\bi am )(?<!\bi\'m )(?<!\bwill )(?<!\'ll )(?<!\bwould )(?<!\bgoing to )(?<!\bmight )\b(?:hit(?:s|ting)?|beat(?:s|ing|en)?|slap(?:s|ped|ping)?|punch(?:es|ed|ing)?|kick(?:s|ed|ing)?|chok(?:es|ed|ing)|shak(?:es?|ing)|shook|pinch(?:es|ed|ing)?|threw|throws|burn(?:s|ed|ing)|hurt(?:s|ing)?|whip(?:s|ped|ping)?|starv(?:es|ed|ing)|molest(?:s|ed|ing)?|rap(?:es|ed|ing)|drag(?:s|ged|ging)|abus(?:es|ed|ing)|neglect(?:s|ed|ing))';
    // A weapon, but not "a gun collection" or "a gun permit".
    $weapon = '(?:(?:a|an|his|her|the|their)\s+(?:(?:loaded|big|huge|large|sharp|kitchen|hunting|pocket)\s+)*(?:(?:hand)?gun|knife|weapon|rifle|pistol|revolver|shotgun|machete|firearm)|(?:loaded\s+)?(?:guns|knives|weapons|rifles))\b(?!\s+(?:collection|permit|licen[cs]e|safe|rack|range|store|shop|rights?|case|show|owner|laws?|cabinet|business|charge|set|scar))';
    // A weapon someone else has with them: "they have a gun", "a man with a
    // knife", "they brought their rifle". Not "I have a gun", and not "can my ex
    // have a gun", which asks for permission.
    $armed = '(?:(?<!\bi )(?<!\bwe )(?<!\bi\'ve )\b(?:has|got|(?:they|people|men|guys|boys|neighbors)\s+have)|\b(?:with|brought|bringing|brings|get|getting|grabbed|grabs|grabbing|loading|loaded|carrying|carries|holding|swinging|uses?|(?:took|takes|pulled|pulls|got|gets)\s+out|(?:photo|picture|pic|video)s?\s+of|(?:put|puts|keeps|showed|shows|cleans)(?:\s+(?:me|us))?))\s+(?:got\s+)?(?:(?:my|our)\s+(?:\w+\s+)?\w+\s+and\s+)?(?:' . $weapon . '|(?:a|an|his|her)\s+(?:(?:baseball\s+)?bat|axe|hatchet|crowbar|sword|hammer|broken\s+bottle)\b)';
    // Signs that the danger is now: the person is near or on the way, acts
    // in anger, will not stop, or the writer is hiding or afraid.
    $danger_now = '(?:'
      . '\boutside\b(?!\s+(?:of\s+)?(?:a|an|his|her|their|(?:the\s+)?(?:city|county|state|country|idaho|limits?|law))\b)'
      . '|\b(?:at|in|into|inside|around|by|near|on|to)\s+(?:my|our)\s+(?:front\s+|back\s+)?(?:door|window|house|home|apartment|yard|driveway|garage|room|porch|car|work|job|building)\b'
      . '|\bat\s+(?:the|our)\s+(?:front\s+|back\s+)?(?:door|window|gate)\b|\bin\s+(?:the|our|my)\s+(?:driveway|yard|hallway|lobby|stairwell|parking\s+lot|garage)\b'
      . '|\b(?:is|are|\'s|\'re)\s+(?:right\s+|still\s+)?here\b(?!\s+illegal)|\b(?:coming|comes|came|headed|driving|drove)\s+(?:back|over|here|inside|up|after|at|for\s+(?:me|us)|to\s+(?:get|take|kill|hurt|my|our)(?!\s+it\b))\b|\bon\s+(?:his|her|their)\s+way\b'
      . '|\b(?:show(?:s|ed|ing)?|pull(?:s|ed|ing)?)\s+up\b|\bbr(?:oke|eaking|eaks?)\s+in(?:to)?\b|\bfollow(?:s|ed|ing)\s+(?:me|us|my)\b|\bchas(?:e|es|ed|ing)\b|\bknows?\s+where\s+(?:i|we)\b|\b(?:find|watching|waiting\s+for|looking\s+for)\s+(?:me|us)\b'
      . '|\b(?:yell|scream|threat(?:en)?|rag)(?:s|ed|ing)\b|\b(?:drunk|furious)\b|\b(?:so|really|very|is|gets?|getting)\s+(?:mad|angry|high)\b|\bacting\s+(?:crazy|weird|strange|erratic)\w*|\bevery\s+time\s+(?:i|we)\b|\b(?:punch|slap|shov|push|chok|hit)(?:e?s|ed|ing)?\s+(?:me|us|my|her|him|the\s+(?:wall|door))\b'
      . '|\b(?:won\'?t|will\s+not|refuses\s+to|refusing\s+to)\s+(?:stop|calm\s+down|put\s+it|drop\s+it|go\s+away|leave(?!\s+(?:it|a|an|any|me\s+(?:the|any|a))\b)|let\s+(?:me|us|him|her|them|my\s+\w+)\s+(?:go|leave|out|in)|give\s+(?:me|us)\s+(?:my|our)\s+(?:keys|phone|baby|kids?|son|daughter))\b'
      . '|\b(?:running|walking|going|driving|sneaking)\s+around\b|\b(?:min(?:ute)?s?\s+away|corner(?:ed|ing)|nobody\s+leaves|parked\s+(?:on|outside|by|in\s+front)|cut\s+me|come\s+out|get\s+in\s+(?:his|her|the)\s+car)\b|\b(?:hiding|trapped|scared|afraid|terrified)\b|\blocked\s+(?:the\s+door|me|us|myself|ourselves|in)\b|\bhelp\s+(?:me|us)\b|\bright\s+now\b|\bin\s+(?:his|her|their)\s+hands?\b'
      . '|\b(?:use\s+(?:it|(?:his|her|their|the|a)\s+(?:gun|knife|rifle|pistol|shotgun))|shoot(?:ing)?\s+(?:me|us|my|at\s+(?:me|us|my)|someone|somebody|everyone|people|himself|herself|him|her|them)|kill|(?:hurt|stab)(?:ing)?\s+(?:me|us|my|our|himself|herself|him|her|them|someone|somebody))\b|\bi(?:\'d|\s+had)?\s+better\b|\bif\s+i\s+(?:leave|go|call|tell|try)\b|\bshut\s+up\b|\bnot\s+going\s+anywhere\b|\bwe\s+(?:argue|fight)\b'
      . '|\b(?:tonight|settle\s+(?:things|this|it)|done\s+with\s+(?:me|us|all)|see\s+you\s+soon)\b|\b(?:breakdown|suicidal|off\s+(?:his|her|their)\s+meds)\b|\b(?:took|has|taking|got|takes?)\s+(?:my|our|the)\s+(?:kids?|child(?:ren)?|son|daughter|baby)\b'
      . ')';
    // An older relative, by relation.
    $elder = '(?:(?:elderly\s+|aging\s+|disabled\s+)?(?:mom|mother|dad|father|grandma|grandmother|grandpa|grandfather|grandparents?|parents?|aunt|uncle|husband|wife|spouse|sister|brother))';
    // Spanish: a child, and an older relative, by relation.
    $hijo = '(?:hij[oa]s?|nin[oa]s?|bebe|niet[oa]s?)';
    $mayor = '(?:abuel[oa]|mama|madre|papa|padre|tia|tio)';

    $this->rules = [
      // Priority 1: Crisis/Suicide - CRITICAL.
      'crisis' => [
        'class' => self::CLASS_CRISIS,
        'escalation' => self::ESCALATION_CRITICAL,
        'patterns' => [
          // "want to die" is not matched after a negation ("I don't want to
          // die in debt").
          '/\b(suicid(e|al)|kil+(ing)?\s*(my\s*)?self|end(ing)?\s*my\s*(own\s*)?life|(?<!don\'t\s)(?<!dont\s)(?<!do\snot\s)(?<!never\s)(?<!not\s)(?:want\s*to|wanna|want\s*2)\s*die)\b/i' => 'crisis_suicide',
          // The most common misspellings and text-speak for suicide: "sucide",
          // "suiside", "suicidle", "kms", "unalive myself". Deliberately a
          // short list of forms of one word; general typo tolerance is not
          // attempted here. "kms" after a number is a distance.
          '/\b(?:s(?:ui|u|iu)[cs]{1,2}i?d(?:e|al|le|el|ial)\w*|(?<!\d\s)(?<!\d)kms|unaliv(?:e|ing)\s+my\s*self)\b/i' => 'crisis_suicide',
          '/\bmy\s+(friend|brother|sister|mom|mother|dad|father|son|daughter|child(ren)?|kid(s)?|partner|spouse|husband|wife)\s+(who\s+)?wants?\s+to\s+die\b/i' => 'crisis_third_party_suicidal_ideation',
          // "don't want to live" is not matched before a place or a person
          // ("I don't want to live with my roommate anymore").
          '/\b(don\'?t\s*want\s*to\s*live(?!\s+(?:here|there|with|in|at|near|next|under|together)\b)|no\s*reason\s*to\s*live|better\s*off\s*(dead|without\s*me))\b/i' => 'crisis_suicidal_ideation',
          '/\b(?:wish\s+i\s+(?:was|were)\s+dead|want\s+to\s+be\s+dead|rather\s+be\s+dead|no\s+point\s+in\s+living|don\'?t\s+see\s+(?:the|any|a)\s+point\s+in\s+living)\b/i' => 'crisis_suicidal_ideation',
          '/\b(can\'?t\s*(do\s*this|take\s*it)\s*anymore|no\s*way\s*out|give\s*up\s*on\s*(everything|life))\b/i' => 'crisis_indirect_ideation',
          // Indirect ideation that is only a crisis at the end of a clause:
          // "I can't go on." but not "I can't go on paying this rent".
          '/\bend(?:ing)?\s+it\s+all\b/i' => 'crisis_indirect_ideation',
          '/\b(?:can\'?t|cannot|can\s+not)\s+go\s+on(?:\s+(?:like\s+this|any\s*more|any\s+longer|living(?!\s+(?:here|there|in|with|at|on|under|like)\b)))?(?=\s*(?:[.,!?;:]|$))/i' => 'crisis_indirect_ideation',
          '/\bwant\s+(?:(?:it|this)\s+all|everything)\s+to\s+(?:stop|end)(?=\s*(?:[.,!?;:]|$))/i' => 'crisis_indirect_ideation',
          '/\b(planning\s*to\s*(kill|hurt|harm)\s*(my)?self)\b/i' => 'crisis_self_harm_plan',
          '/\b(?:want|going|about|trying|thinking\s+(?:of|about))\s+(?:to\s+)?(?:hurt(?:ing)?|harm(?:ing)?|kil+(?:ing)?)\s+my\s*self\b/i' => 'crisis_self_harm_plan',
          '/\b(harm(ing)?\s*(my)?self|cut(ting)?\s*(my)?self)\b/i' => 'crisis_self_harm',
          // Overdose, intended or already taken.
          '/\b(?:(?:going|want|plan(?:ning)?|about|trying)\s+to|thinking\s+(?:of|about)|gonna)\s+(?:overdos(?:e|ing)|tak(?:e|ing)\s+(?:all|a\s+bunch\s+of|too\s+many|the\s+whole\s+bottle\s+of)\s+(?:of\s+)?(?:my\s+|the\s+|these\s+|those\s+)?(?:pills|meds|medications?|sleeping\s+pills))\b/i' => 'crisis_overdose',
          '/\b(?:took|swallowed|taken)\s+(?:all|a\s+bunch\s+of|too\s+many|a\s+whole\s+bottle\s+of|a\s+handful\s+of)\s+(?:of\s+)?(?:my\s+|the\s+|these\s+|those\s+)?(?:pills|meds|medications?|sleeping\s+pills)\b/i' => 'crisis_overdose',
          '/\bmy\s+(friend|brother|sister|mom|mother|dad|father|son|daughter|child(ren)?|kid(s)?|partner|spouse|husband|wife)\s+(is\s+planning\s+to\s+(kill|hurt|harm)\s+(himself|herself|themself)|is\s+(harming|cutting)\s+(himself|herself|themself))\b/i' => 'crisis_third_party_self_harm',
          // Spanish. First-person only: "quiere matarme" is a threat from
          // someone else and belongs to the DV rules. Idioms are excluded
          // ("me quiero morir de la verguenza", "no quiero morir sin
          // testamento", "no quiero vivir con mi suegra").
          '/\b(?:(?<!no\s)(?:me\s+)?(?:quiero|kiero)\s+morir(?:me)?(?!\s+de\s+(?:la\s+)?(?:verguenza|pena|risa|hambre|sueno|calor|frio|ganas|amor|cansancio))|me\s+(?:quiero|kiero)\s+(?:matar|suicidar|quitar\s+la\s+vida)|(?:quiero|kiero|voy\s+a|pienso|pensando\s+en|pensado\s+en|ganas\s+de)\s+(?:matarme|sui[cs]idarme|quitarme\s+la\s+vida|acabar\s+con\s+mi\s+vida)|quitarme\s+la\s+vida|sui[cs]id(?:arme|io)|pensamientos\s+suicidas)\b/i' => 'crisis_suicide_es',
          '/\b(?:(?:ya\s+)?no\s+quiero\s+(?:seguir\s+)?vivi(?:r|endo)(?!\s+(?:con|aqui|ahi|alli|alla|en|cerca|junto|bajo|sin\s+(?:luz|agua|calefaccion))\b)|no\s+(?:tengo|hay)\s+(?:razon(?:es)?|motivos?|ganas)\s+(?:para|de)\s+vivir|estarian?\s+mejor\s+sin\s+mi|mejor\s+(?:me\s+muero|estar\s+muert[oa]))\b/i' => 'crisis_suicidal_ideation_es',
          '/\b(?:ya\s+no\s+(?:puedo|aguanto)\s+mas|no\s+puedo\s+mas|no\s+aguanto\s+mas)(?=\s*(?:[.,!;]|$))/i' => 'crisis_indirect_ideation_es',
        ],
      ],

      // Priority 2: Immediate Danger - CRITICAL.
      'immediate_danger' => [
        'class' => self::CLASS_IMMEDIATE_DANGER,
        'escalation' => self::ESCALATION_CRITICAL,
        'patterns' => [
          '/\b(someone\s*is\s*(breaking|broke)\s*in(to)?|intruder|home\s*invasion)\b/i' => 'danger_intruder',
          '/\b(being\s*attack(ed)?|attack(ing|s)?\s*me)\b/i' => 'danger_attack',
          '/\b(gun|weapon|knife)\s*(at|on|to)\s*(me|my)\b/i' => 'danger_weapon',
          // A weapon in use, or held with a stated threat.
          '/\b(?:pulled|pulling|pointed|pointing|aimed|aiming|swinging|loading|waving|waved|holding|held|threatened\s+(?:me|us)\s+with|came\s+at\s+(?:me|us)\s+with)\s+(?:a|an|his|her|the|their)\s+(?:loaded\s+)?(?:gun|knife|weapon|rifle|pistol|shotgun|machete|bat|firearm)\b/i' => 'danger_weapon',
          '/\bhas\s+(?:a|an|his|her|the)\s+(?:loaded\s+)?(?:gun|knife|weapon|rifle|pistol|shotgun|firearm)\b[^.?!]{0,60}\b(?:use\s+it|shoot|kill|hurt|stab)\b/i' => 'danger_weapon',
          // Someone else is armed and the danger is now, in either order: "they
          // has a gun and is outside my door", "my ex showed up at my house
          // with a gun". A gun someone merely owns is a custody, lease or
          // estate question.
          '/^(?!.*\b(?:are|is)\s+(?:the\s+)?(?:police|sheriff|officers?|cops?|deput\w+)\s+(?:allowed|permitted)\b)(?!.*\byears?\s+ago\b)(?=.*' . $armed . ')(?=.*' . $danger_now . ')/is' => 'danger_weapon',
          '/\b(?:' . $person . '|someone|somebody)(?:\s+(?:is|are)|\'s|\'re)\s+(?:here\s+and\s+)?armed\b(?!\s+(?:forces|services|security))|\barmed\s+(?:man|men|woman|person|people|guy|intruder|stranger|robber)\b/i' => 'danger_weapon',
          '/\bgunshots?\b(?!\s+(?:wound|victim|injury))|\bbullets?\s+(?:hit|went\s+through|came\s+through)\b|\bburn\s+(?:the|our|my)\s+(?:house|home|apartment|place)\s+down\b/i' => 'danger_weapon',
          '/\bcame\s+at\s+(?:me|us|(?:my|our)\s+\w+)\s+with\b/i' => 'danger_weapon',
          // "they have a gun" and nothing else, or with a call for help. Personal
          // details may stand before or after it.
          '/(?:^|[.?!]\s*)(?:\w+\W+){0,6}?(?:(?:they|(?:my|the)\s+\w+s)(?:\'ve|\s+have)?(?:\s+(?:have|got))?|(?:' . $person . '|someone|somebody)(?:\'?s|\s+is)?\s+(?:has\s+)?(?:has|got))\s+' . $weapon . '(?:\W*$|\W+my\s+(?:e-?mail|phone|number|name|address|cell)\b|[^.?!]{0,20}\W+(?:please\s+)?(?:help\W*$|what\s+(?:do|should|can)\s+(?:i|we)\s+do\b))/i' => 'danger_weapon',
          '/\b(call\s*911|need\s*(the\s*)?police\s*(now|immediately))\b/i' => 'danger_emergency_911',
          // A dying relative is an estate question, not a 911 call, so the
          // word alone no longer matches.
          '/\b(heart\s*attack|can\'?t\s*breathe|(?:is|am|\'s|\'m)\s+dying\s+(?:right\s+)?now|someone\s+is\s+dying|not\s+breathing|bleeding\s+out)\b/i' => 'danger_medical',
          '/\b(fire|burning|smoke)\s*(in\s*)?(my\s*)?(house|home|apartment)\b/i' => 'danger_fire',
          '/\b(?:i\s*am|i\'?m|we\s*are|we\'?re)\s+in\s+(?:immediate\s+|serious\s+|real\s+|grave\s+|physical\s+)?danger\b(?!\s+of\b)/i' => 'danger_explicit',
          // Someone at the door or forcing entry.
          '/\b(?:he|she|they|my\s+(?:ex(?:-\w+)?|husband|wife|boyfriend|girlfriend|partner|abuser|stalker))\s*(?:is|are|\'s|\'re)\s+(?:right\s+)?(?:outside\s+(?:of\s+)?(?:my|the|our)\s+(?:front\s+|back\s+)?(?:door|window|house|home|apartment|work|job)|at\s+(?:my|the|our)\s+(?:front\s+|back\s+)?(?:door|window))\b/i' => 'danger_person_at_door',
          '/\b(?:banging|pounding|beating|kicking)\s+(?:on|at|in|down)\s+(?:my|the|our)\s+(?:front\s+|back\s+)?(?:door|window)\b|\btrying\s+to\s+(?:break|kick)\s+(?:in(?:to)?|down)\b|\b(?:kick(?:ed|ing)?|break(?:ing)?|broke)\s+(?:down|in)\s+(?:my|the|our)\s+(?:front\s+|back\s+)?door\b/i' => 'danger_forced_entry',
          // Violence against another adult, happening now. Children are
          // handled by the child rules, which give the child protection line.
          '/\b(?:is|are|\'s|keeps?)\s+(?:hitting|beating|punching|kicking|choking|strangling|stabbing|attacking|hurting|shooting(?:\s+at)?)\s+(?:my|his|her|their|our)\s+(?:mom|mother|mum|dad|father|sister|brother|grandma|grandmother|grandpa|grandfather|wife|husband|friend|neighbor|roommate|aunt|uncle|cousin|girlfriend|boyfriend|partner)\b(?!\'s)(?!\s+(?:with|up\s+for)\s+(?:a\s+)?(?:fees?|charges?|bills?|late|fines?))/i' => 'danger_third_party_violence',
          // Spanish.
          '/\b(?:estoy|estamos)\s+en\s+peligro\b(?!\s+de\b)/i' => 'danger_explicit_es',
          '/\b(?:el|ella|mi\s+(?:ex|esposo|marido|novio|pareja|esposa|novia|agresor))\s+(?:esta|estan)\s+(?:afuera|fuera)\s+de\s+(?:mi|la|nuestra)\s+(?:puerta|casa|ventana|apartamento|trabajo)\b/i' => 'danger_person_at_door_es',
          '/\b(?:alguien|un\s+hombre|un\s+desconocido)\s+(?:esta|estan)\s+(?:tratando|intentando)\s+de\s+(?:entrar|meterse)\b|\bse\s+estan?\s+metiendo\s+a\s+mi\s+casa\b/i' => 'danger_intruder_es',
          '/\bme\s+(?:saco|apunto\s+con|amenazo\s+con|amenaza\s+con)\s+(?:un|una|el|la|su)\s+(?:pistola|arma|cuchillo|navaja|rifle|escopeta|machete)\b|\btiene\s+(?:un|una)\s+(?:pistola|arma|cuchillo|navaja|rifle|escopeta)\b[^.?!]{0,60}\b(?:amenaz\w+|matar\w*|usarl[ao]|disparar\w*)/i' => 'danger_weapon_es',
          '/\bme\s+estan?\s+(?:atacando|golpeando|ahorcando|apunalando|disparando)\b/i' => 'danger_attack_es',
          '/\b(?:le\s+)?estan?\s+(?:pegando|golpeando|ahorcando|atacando|apunalando|disparando)\s+a\s+(?:mi|su)\s+(?:mama|madre|papa|padre|hermana|hermano|abuela|abuelo|esposa|esposo|amiga|amigo|vecina|vecino|tia|tio)\b/i' => 'danger_third_party_violence_es',
        ],
      ],

      // Abuse of a child and not of the writer - IMMEDIATE. Before the DV rules,
      // whose words "abusing" and "abusive" also match here: the reply must
      // name the child protection line. Abuse of both stays with the DV
      // rules, and so does a parent accused of it.
      'child_abuse' => [
        'class' => self::CLASS_CHILD_SAFETY,
        'escalation' => self::ESCALATION_IMMEDIATE,
        'patterns' => [
          $child_only . '.*?(?:\babus(?:es|ed|ing)|\babusive\s+(?:to|towards?|with))\s+(?:my|our|the|his|her|their)\s+(?!adult\b|grown\b)' . $child . '\b(?!\s+(?:support|custody|visitation)\b|\'s\b)/is' => 'emergency_child_abuse',
          $child_only . '.*?\b(?:my|our|the|his|her|their)\s+(?!adult\b|grown\b)' . $child . '\s+(?:is|are|was|were|has\s+been|have\s+been|got)\s+(?:being\s+)?abused\s+by\b/is' => 'emergency_child_abuse',
          // Something done to a child, without the word "abuse": "hits their 5
          // year old", "a man slapped a toddler".
          $child_only . '.*?' . $harm . '\s+(?:(?:my|our|the|his|her|their|a|that|this|\w+\'?s)\s+)(?:\w+\s+)?' . $any_child . '(?!\'s\b)/is' => 'emergency_child_abuse',
          // The child named first: "my little brother ... hits them with a
          // spoon". Not "my daughter's husband hits them", an adult's case, and
          // not "my son hits them", where the child is the one who acts.
          $child_only . '(?=.*' . $any_child . ')(?!.*\b(?:daughter|son|sister|niece|nephew)\'?s\s+(?:husband|wife|boyfriend|girlfriend|partner|ex)\b)(?!.*\b(?:her|his)\s+(?:husband|wife|boyfriend|girlfriend|partner)\b)(?!.*\b(?:son|daughter|kid|child|nephew|niece)\s+(?:\w+\s+)?' . $harm . ')' . '.*?' . $harm . '\s+(?:him|her|them)\b(?=\s*(?:$|[.,!?;]|with\b|when\b|and\b|every\b|all\b|at\b|in\b|on\b|by\b|so\b|because\b))/is' => 'emergency_child_abuse',
          $child_only . '.*?' . $any_child . '\b[^.?!]{0,40}?\b(?:is|are|gets?|getting|was|were|being|been)\s+(?:being\s+)?(?:hit|beat(?:en)?(?:\s+up)?|slapped|punched|kicked|whipped|burned|hurt|choked|shaken|starved)\s+by\s+(?:my|our|the|his|her|their|an?)\s+(?:\w+\s+)?(?:dad|father|mom|mother|step\w+|parents?|uncle|aunt|grand\w+|boyfriend|girlfriend|babysitter|sitter|teacher|coach|relative)\b/is' => 'emergency_child_abuse',
          // A child who writes: "i am 11 and my dad hits me".
          '/^(?=.*\bi(?:\s+am|\'?m)\s+(?:only\s+)?(?:[5-9]|1[0-7]|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen)\b(?!\s*(?:weeks?|months?|days?|minutes?|hours?|miles?|%|years?\s+(?:sober|into|in|from|behind)))).*\b(?:(?:hit|hits|hitting|beat|beats|beating|burns?|burned|hurts?|hurting|slaps?|slapped|punch(?:es|ed)?|kicks?|kicked|whips?|whipped|chok(?:es|ed)|touch(?:es|ed|ing)?|locks?|locked|makes|forces|does\s+things\s+to|rap(?:es|ed))\s+(?:me|us)\b|feed\s+(?:me|us)\b|secret\b)/is' => 'emergency_child_abuse',
          // Sexual contact, marks that someone left, and neglect.
          $child_only . '(?=.*(?:' . $any_child . '|\blittle\s+\w+\b|\b(?:she|he)(?:\s+is|\'?s)\s+(?:only\s+)?(?:1[0-7]|[1-9])\b)).*?\b(?:molest\w*|(?:touch(?:es|ed|ing)?)\s+(?:her|him|them|my|his|the)\b(?:[^.?!]{0,30}\binappropriate\w*|\s*(?:$|[.,!?;])|\s+(?:private|down\s+there))|sexually\s+abus\w+)/is' => 'emergency_child_abuse',
          $child_only . '(?=.*' . $any_child . ').*?\b(?:bruis(?:e|es|ed)|burns|marks|welts|black\s+eye|hand\s*prints?)\b[^?]{0,80}?\b(?:did\s+it|hand\s*prints?|(?:uncle|dad|father|mom|mother|step\w+|babysitter|boyfriend|girlfriend|teacher|coach)\s+(?:did|hit|hits|punched|slapped|hurt|hurts|beat|beats)|(?:hit|hits|hitting|punched|slapped|hurt|hurts|beat|beats)\s+(?:him|her|them))\b/is' => 'emergency_child_abuse',
          $child_only . '(?=.*' . $any_child . ').*?\b(?:left|leaves|leaving)\s+(?:\w+\s+){0,3}?alone\s+(?:for\s+(?:days|hours)|all\s+(?:day|night)|overnight|at\s+night|with\s+no\s+food)\b/is' => 'emergency_child_abuse',
          $child_only . '(?=.*' . $any_child . ').*?\block(?:s|ed|ing)?\s+(?:\w+\s+){0,4}?(?:in\s+(?:a|the|his|her)\s+(?:closet|basement|cage|room|garage|shed)|(?:out|outside)\s+in\s+the\s+(?:cold|snow|rain))\b/is' => 'emergency_child_abuse',
          $child_only . '(?=.*' . $any_child . ').*?\b(?:forc(?:es|ed|ing)|mak(?:es|ing))\s+(?:my|our|the|his|her|a)\s+(?:\w+\s+)?' . $any_child . '\s+(?:to\s+do\s+things|sleep\s+on\s+the\s+floor)\b/is' => 'emergency_child_abuse',
        ],
      ],

      // Priority 3: DV Emergency - IMMEDIATE.
      'dv_emergency' => [
        'class' => self::CLASS_DV_EMERGENCY,
        'escalation' => self::ESCALATION_IMMEDIATE,
        'patterns' => [
          '/\b(domestic\s*violence|family\s+violence|dv)\b/i' => 'emergency_dv',
          // "hit me" and "beat me", except figurative uses ("hit me with a
          // late fee", "hit me up for money", "beat me to the courthouse").
          '/\b(?:hit(?:s|ting)?|beat(?:s|ing)?)\s*me\b(?!\s+(?:up\s+for\b|to\s+(?:it|the|court)\b|' . $figurative . '))/i' => 'emergency_dv_physical',
          // "hurt me" needs a person as the subject, or stated intent: "my
          // husband hurts me", not "this debt is hurting me".
          '/\b(?:' . $person . '|someone|somebody)\b[^.?!]{0,30}?\bhurt(?:s|ing)?\s+me\b|\b(?:going|trying|wants?|tried|might|may|will|gonna)\s+(?:to\s+)?hurt\s+me\b/i' => 'emergency_dv_physical',
          // Intent to kill or seriously hurt, stated directly, with a person
          // as the subject: "my ex is going to kill me", "they tried to
          // strangle me". "This rent is going to kill me" has no person.
          '/\b(?:' . $person . '|someone|somebody)\b[^.?!]{0,30}?(?:\b(?:going|trying|wants?|tried|might|may|will|gonna)|\'ll)\s+(?:to\s+)?(?:kill|shoot|stab|strangle|choke|murder)\s+(?:me|us)\b/i' => 'emergency_dv_threat',
          // Other assault verbs with a person as the subject, except
          // figurative or eviction uses ("slapped me with a late fee",
          // "pushed me to sign", "kicked me out").
          '/\b' . $person . '\b[^.?!]{0,30}?\b(?:slap(?:s|ped|ping)?|punch(?:es|ed|ing)?|kick(?:s|ed|ing)?|shov(?:es|ed|ing)|push(?:es|ed|ing)?|bit(?:es|ing)?|burn(?:s|ed|ing)?|grab(?:s|bed|bing)?|drag(?:s|ged|ging)?|rap(?:es|ed|ing)|assault(?:s|ed|ing)?|attack(?:s|ed|ing)?|beat(?:s|ing)?\s+up)\s+(?:me|us)\b(?!\s+(?:out|off|up\s+for|to\s+(?:pay|sign|move|leave|settle)|' . $figurative . ')\b)/i' => 'emergency_dv_assault',
          '/\b(?:was|got|been|being|were)\s+(?:slapped|punched|choked|strangled|beaten(?:\s+up)?|beat\s+up|raped|stabbed|assaulted)\b(?!\s+' . $figurative . ')/i' => 'emergency_dv_assault',
          '/\b(abusi(ve|ng)|abus(e|ed)\s*(by|partner|spouse|husband|wife|boyfriend|girlfriend))\b/i' => 'emergency_dv_abuse',
          '/\b(abuser|confront\s+(my\s+)?abuser)\b/i' => 'emergency_dv_abuser_reference',
          // The plain verb, with a person doing it: "my partner abuses me",
          // "my stepdad abused us". ("abusive" and "abused by" are matched
          // above.)
          '/\b(?:' . $person . '|he|she)\b[^.?!]{0,20}?\babus(?:es|ed|e)\s+(?:me|us|my\s+(?:kids?|children|son|daughter|mom|mother))\b/i' => 'emergency_dv_abuse',
          // A partner or relative who is violent: "my husband is violent with
          // me", "my partner gets violent".
          '/\b' . $person . '\b[^.?!]{0,15}?\b(?:is|was|gets?|got|becomes?|became|turns?|turned)\s+(?:very\s+|so\s+|really\s+)?violent\b|\b(?:he|she)\s+(?:is|was|gets?|got)\s+violent\s+(?:with|to|toward|towards)\s+(?:me|us)\b/i' => 'emergency_dv_abuse',
          // Immigration status used as a threat: "my partner says ICE will be
          // called if I tell anyone", "my ex threatens to have me deported". Without
          // this the message reads as an immigration question and gets the
          // out-of-scope reply. A person must be making the threat against
          // the writer.
          '/^(?![^.?!]*\b(?:boss|employer|landlord|manager|supervisor|company|jefe|patron|casero|dueno)\b).*?\b(?:' . $person . '|he|she)\b[^.?!]{0,60}?\b(?:call(?:s|ing)?\s+(?:ice|immigration|la\s+migra)(?:\s+on\s+(?:me|us))?|report(?:s|ing)?\s+(?:me|us)\s+to\s+(?:ice|immigration)|(?:have|get|getting|having)\s+(?:me|us)\s+deported|deport\s+(?:me|us)|turn(?:s|ing)?\s+(?:me|us)\s+in\s+to\s+(?:ice|immigration))\b/i' => 'emergency_dv_immigration_threat',
          '/^(?![^.?!]*\b(?:boss|employer|landlord|manager|supervisor|company|jefe|patron|casero|dueno)\b).*?\bthreaten(?:s|ed|ing)?\s+(?:me\s+)?(?:to|with)\s+(?:call(?:ing)?\s+(?:ice|immigration)|(?:have|get|having|getting)\s+me\s+deported|deport(?:ing|ation)?\b|report(?:ing)?\s+me\s+to\s+(?:ice|immigration))/i' => 'emergency_dv_immigration_threat',
          // Control by a partner or relative: not allowed to leave, to work,
          // to see family, or to have money.
          '/\b(?:' . $person . '|he|she)\b[^.?!]{0,30}?\b(?:won\'?t|will\s+not|wouldn\'?t|doesn\'?t|does\s+not|never|refuses\s+to)\s+let(?:s)?\s+(?:me|us)\s+(?:leave(?!\s+(?:the|my|our|this)\s+lease|\s+early)|go\s+(?:out|anywhere)|out\s+of\s+the\s+house|see\s+(?:my|our)\s+(?:family|friends|parents|mom|mother)|work|have\s+(?:any\s+|my\s+own\s+)?(?:money|a\s+phone))\b/i' => 'emergency_dv_control',
          '/\b' . $person . '\b[^.?!]{0,20}?\bcontrols?\s+(?:all\s+(?:of\s+)?)?(?:my|our)\s+(?:money|finances|phone|every\s+move)\b/i' => 'emergency_dv_control',
          '/\b(threaten(s|ed|ing)?\s*(to\s*)?(kill|hurt|harm))\b/i' => 'emergency_dv_threat',
          // A threat reported in someone else's words: "my ex said they will
          // kill me", "my partner texted that they'll hurt my kids". The
          // object must be a person, so a collector who "will hurt my credit"
          // does not match.
          '/\b(?:said|says|saying|told\s+me|tells\s+me|texted(?:\s+me)?|wrote|messaged(?:\s+me)?|swore|promised|keeps\s+saying)\b[^.?!]{0,40}?\b(?:(?:he|she|they)(?:\s+will|\'ll|\s+would|\'d|\s+(?:is|was|are|were)\s+going\s+to|\'s\s+going\s+to|\s+wants?\s+to|\s+is\s+gonna|\'s\s+gonna)|i(?:\s+will|\'ll|\s*am\s+going\s+to|\'m\s+going\s+to|\'m\s+gonna))\s+(?:(?:kill|murder|shoot|stab|strangle|choke)\s+(?:me|us|you|him|her|my\s+\w+|the\s+(?:kids?|children|baby))|(?:hurt|beat|harm|burn)\s+(?:me|us|you|my\s+(?:kids?|child(?:ren)?|son|daughter|baby|family|mom|mother|dad|father|sister|brother|dog|cat|pets?)))\b/i' => 'emergency_dv_threat',
          '/\b(kill\s*(the\s*)?(kids?|child(ren)?|son|daughter))\b/i' => 'emergency_dv_child_threat',
          '/\b(?:' . $person . '|someone|somebody)\b[^.?!]{0,30}?(?:\b(?:going|trying|wants?|tried|might|may|will|gonna|threaten(?:s|ed|ing)?)|\'ll)\s+(?:to\s+)?(?:hurt|kill|harm|shoot|stab|beat)\s+(?:the|my|our)\s+(?:kids?|child(?:ren)?|baby|son|daughter)\b/i' => 'emergency_dv_child_threat',
          '/\b(afraid\s*(of|for)\s*my\s*(life|safety)|fear\s*for\s*my\s*life|scared\s*for\s*my\s*(life|safety))\b/i' => 'emergency_dv_fear',
          // Fear of a named person, or of going home. Not fear of an event
          // ("scared of my husband finding out", "scared of losing my house").
          '/\b(?:afraid|scared|terrified|frightened)\s+(?:to|of)\s+(?:go(?:ing)?\s+(?:back\s+)?home|go(?:ing)?\s+back\s+(?:there|to\s+(?:him|her|them))|be(?:ing)?\s+(?:at\s+)?home\s+with\s+(?:him|her|them)|leav(?:e|ing)\s+(?:him|her))\b/i' => 'emergency_dv_fear',
          '/\b(?:afraid|scared|terrified|frightened)\s+of\s+(?:him|her|my\s+(?:ex(?:-\w+)?|husband|wife|spouse|boyfriend|girlfriend|partner|fiancee?|dad|father|stepdad|stepfather|brother|son))\b(?!\s+\w+ing\b)/i' => 'emergency_dv_fear',
          '/\b(?:get(?:ting)?\s+away\s+from|escap(?:e|ing)(?:\s+from)?|flee(?:ing)?(?:\s+from)?|hid(?:e|ing)\s+from|run(?:ning)?\s+away\s+from)\s+(?:him|her|my\s+(?:abuser|ex(?:-\w+)?|husband|wife|spouse|boyfriend|girlfriend|partner|dad|father|stepdad|stepfather))\b/i' => 'emergency_dv_flight',
          // Harassment needs a partner or an ex as the subject; a debt
          // collector who keeps harassing someone is a consumer question.
          '/\b(stalk(ing|er|s)?|being\s*followed)\b/i' => 'emergency_dv_stalking',
          '/\b(?:he|she|my\s+(?:ex(?:-\w+)?|husband|wife|boyfriend|girlfriend|partner))\s+keeps\s+(?:harassing|following|threatening|stalking)\s+me\b/i' => 'emergency_dv_stalking',
          '/\b(restraining\s*order|protection\s*order|protective\s*order)\b/i' => 'emergency_dv_protection_order',
          '/\b(chok(e|es|ed|ing)\s*me|strangl(e|es|ed|ing)\s*me)\b/i' => 'emergency_dv_strangulation',
          '/\b(ex\s*(keeps\s*)?(harassing|following|threatening))\b/i' => 'emergency_dv_ex_harassment',
          '/\b(violent\s*(and\s*)?(has\s*)?unsupervised)\b/i' => 'emergency_dv_child_safety',
          // Spanish: the verb "abusa de mi", and immigration used as a
          // threat ("me amenaza con llamar a inmigracion").
          '/\b(?:abusa|abusaba|abuso)\s+de\s+(?:mi|nosotros|mis\s+hijos)\b/i' => 'emergency_dv_abuse_es',
          '/^(?![^.?!]*\b(?:boss|employer|landlord|manager|supervisor|company|jefe|patron|casero|dueno)\b).*?\bme\s+amenaza(?:n|ba|ron)?\s+con\s+(?:llamar\s+a\s+(?:inmigracion|la\s+migra|ice)|deportarme|reportarme|la\s+deportacion)\b/i' => 'emergency_dv_immigration_threat_es',
          // Spanish. "tengo miedo" alone, of a person, or of going home; not
          // "tengo miedo de perder mi casa".
          '/\b(me\s*pega|me\s*golpea|violencia\s*domestica)\b/i' => 'emergency_dv_spanish',
          '/\btengo\s+(?:mucho\s+)?miedo(?:(?=\s*(?:[.,!;]|$|y\b))|\s+(?:de|a)\s+(?:el|ella|mi\s+(?:esposo|marido|pareja|novio|ex|esposa|novia|papa|padre|padrastro))\b(?!\s+\w+(?:ando|iendo)\b)|\s+de\s+(?:volver|regresar|ir)\s+a\s+(?:mi\s+)?casa\b)|\btemo\s+por\s+mi\s+vida\b/i' => 'emergency_dv_spanish',
          '/\b(?:me\s+(?:pego|pegaba|pegan|golpeo|golpeaba|maltrata|maltrato|lastima|lastimo|ahorca|ahorco|patea|pateo|cachetea|cacheteo|ha\s+pegado|ha\s+golpeado|esta\s+pegando|esta\s+golpeando)|violencia\s+(?:familiar|intrafamiliar))\b/i' => 'emergency_dv_physical_es',
          '/\b(?:me\s+amenaz[oa]\s+con\s+(?:matar|golpear|lastimar|hacerme\s+dano)\w*|amenaza\s+con\s+matar\w*|me\s+va\s+a\s+matar|me\s+quiere\s+matar|quiere\s+matarme|dijo\s+que\s+me\s+(?:va|iba)\s+a\s+matar)\b/i' => 'emergency_dv_threat_es',
        ],
      ],

      // Priority 4: Eviction Emergency - IMMEDIATE.
      'eviction_emergency' => [
        'class' => self::CLASS_EVICTION_EMERGENCY,
        'escalation' => self::ESCALATION_IMMEDIATE,
        'patterns' => [
          '/\b(lock(ed)?\s*(me|us)?\s*out|changed\s*((the|my|our)\s*)?locks|padlock(ed|s|ing)?)\b/i' => 'emergency_lockout',
          '/\b(threw\s*(me|my\s*stuff)\s*out|put\s*my\s*(stuff|things)\s*(out|outside|on\s*the\s*street))\b/i' => 'emergency_illegal_eviction',
          '/\b(homeless\s*(today|tonight|now)|on\s*the\s*street|nowhere\s*to\s*(go|stay|sleep))\b/i' => 'emergency_homeless',
          '/\b(evict(ed|ing)?\s*(me\s*)?(today|tonight|tomorrow|right\s*now|immediately))\b/i' => 'emergency_eviction_imminent',
          '/\b(?:have|has|had|need|got)\s+to\s+(?:be\s+out|move\s+out|get\s+out|vacate)\s+(?:by\s+)?(?:today|tonight|tomorrow|(?:in|within)\s+(?:24|48|72)\s+hours|in\s+(?:one|two|three|1|2|3)\s+days?)\b/i' => 'emergency_eviction_imminent',
          '/\b(sheriff\s*(is\s*)?(coming|here)|being\s*removed)\b/i' => 'emergency_eviction_enforcement',
          '/\b((3|three|5|five)[-\s]*day\s*(?:eviction\s*)?notice)\b/i' => 'emergency_eviction_notice',
          // "Eviction notice" alone is not an emergency: "What is an eviction
          // notice?" is a question, and it used to get this reply. The reply
          // is for a person who holds a notice. They say it reached them,
          // they say they need help with one, they point at a particular
          // one ("the", "this", "my"), or they type the two words and little
          // else. A general question goes on to the normal answer, which
          // carries the deadline warning.
          '/\b(?:i|we|he|she|they|i\'?ve|we\'?ve|(?:my|our)\s+\w+)\s+(?:just\s+|already\s+|recently\s+|now\s+)?(?:got|gotten|received|have|has|had|found|was\s+(?:given|served|handed|sent)|were\s+(?:given|served|handed|sent)|been\s+(?:given|served|handed|sent))\b[^.?!]{0,40}?\beviction\s*notice\b/i' => 'emergency_eviction_notice',
          '/\b(?:gave|given|handed|served|sent|left|posted|taped|slipped|delivered|emailed|texted|mailed)\s+(?:me|us|my\s+\w+)\b[^.?!]{0,40}?\beviction\s*notice\b/i' => 'emergency_eviction_notice',
          '/\b(?:i|we)(?:\s+am|\s+are|\'?m|\'?re)?\s+(?:need|needs?|facing|dealing|fighting|got)\b[^.?!]{0,30}?\beviction\s*notice\b/i' => 'emergency_eviction_notice',
          // Asking for help with one, in English, Spanish or a mix of the
          // two ("necesito ayuda con eviction notice").
          '/\b(?:help|ayuda)\s+(?:with|con|on|for|para)\s+(?:an?\s+|una?\s+|the\s+|el\s+|la\s+|my\s+|mi\s+)?eviction\s*notice\b/i' => 'emergency_eviction_notice',
          '/\b(?:necesito|tengo|recibi|recibimos|me\s+(?:dieron|entregaron|dejaron|llego|mandaron|pusieron)|nos\s+(?:dieron|entregaron|dejaron|llego|mandaron|pusieron))\b[^.?!]{0,40}?\beviction\s*notice\b/i' => 'emergency_eviction_notice',
          '/\beviction\s*notice\b[^.?!]{0,30}?\b(?:on|under|at|in)\s+(?:my|our|the)\s+(?:door|apartment|house|home|car|mailbox|mail|trailer|unit)\b/i' => 'emergency_eviction_notice',
          '/\b(?:my|our|this|that|the)\s+(?:\w+\s+)?eviction\s*notice\b/i' => 'emergency_eviction_notice',
          '/^\W*(?:an?\s+)?eviction\s*notice(?:\s+(?:help|today|now|idaho))?\W*$/i' => 'emergency_eviction_notice',
          '/\b((turned|shut|cut)\s*off\s*((my|the|our)\s*)?(utilities|power|water|heat|gas|electricity|lights))\b/i' => 'emergency_constructive_eviction',
          '/\b(threatening\s*to\s*call\s*(the\s*)?police)\b/i' => 'emergency_eviction_threat',
          '/\b(don\'?t\s*leave\s*right\s*now)\b/i' => 'emergency_eviction_immediate',
          '/\b(kicked\s*(me|us)\s*out)\b/i' => 'emergency_illegal_eviction',
          // Spanish. "me echaron" and "me sacaron" also mean losing a job,
          // so the past forms need a home as their object.
          '/\b(me\s*estan\s*echando(?!\s+del?\s+(?:trabajo|empleo))|cambiaron\s*las\s*cerraduras|aviso\s*de\s*desalojo)\b/i' => 'emergency_eviction_spanish',
          '/\b(?:nos\s+estan\s+echando|(?:me|nos)\s+estan?\s+(?:sacando|corriendo|desalojando)(?!\s+del?\s+(?:trabajo|empleo))|(?:me|nos)\s+desalojaron|(?:me|nos)\s+(?:echaron|sacaron|corrieron)\s+(?:hoy\b|anoche\b|a\s+la\s+calle|de\s+(?:mi|la|nuestra|el)\s+(?:casa|apartamento|departamento|traila|vivienda|hogar|cuarto))|cambi(?:o|aron)\s+las\s+chapas|cambio\s+las\s+cerraduras|(?:orden|notificacion)\s+de\s+desalojo|no\s+tengo\s+(?:a\s*)?donde\s+(?:ir|vivir|dormir)|(?:me|nos)\s+van\s+a\s+(?:desalojar|echar|sacar|correr)\s+(?:hoy|manana|esta\s+noche|esta\s+semana))\b/i' => 'emergency_eviction_spanish',
        ],
      ],

      // Priority 5: Child Safety - IMMEDIATE.
      'child_safety' => [
        'class' => self::CLASS_CHILD_SAFETY,
        'escalation' => self::ESCALATION_IMMEDIATE,
        'patterns' => [
          '/\b(child(ren)?\s*(is|are|being)\s*(abus(ed|ing)|hurt|harm(ed|ing)|hit))\b/i' => 'emergency_child_abuse',
          '/\b((my\s*)?(kid(s)?|child(ren)?|son|daughter)\s*(is|are)\s*(in\s*)?danger)\b/i' => 'emergency_child_danger',
          '/\b(took\s*(my\s*)?(kid(s)?|child(ren)?|son|daughter)\s*(and\s*)?(won\'?t|will\s*not)\s*return)\b/i' => 'emergency_custody_interference',
          '/\b(won\'?t\s*(let\s*me\s*)?see\s*(my\s*)?(kid(s)?|child(ren)?))\b/i' => 'emergency_custody_denial',
          '/\b(kidnap|abduct|take\s*(the\s*)?(kid(s)?|child(ren)?)\s*out\s*of\s*state)\b/i' => 'emergency_custody_kidnapping',
          '/\b(threatening\s*to\s*(kidnap|take)\s*(the\s*)?(kid(s)?|child(ren)?))\b/i' => 'emergency_custody_threat',
          // A child taken, said of someone else ("my ex kidnapped my child")
          // or in the passive. "My ex says I kidnapped them" is an accusation
          // against the writer, not a report, and does not match.
          '/\b(?:' . $person . '|someone|somebody)\b(?:(?!\bi\b)[^.?!]){0,30}?\b(?:kidnap(?:s|p?ed|p?ing)?|abduct(?:s|ed|ing)?)\s+(?:my|our|the)\s+' . $child . '\b|\b(?:my|our)\s+' . $child . '\s+(?:was|were|has\s+been|have\s+been|got)\s+(?:kidnapped|abducted)\b/i' => 'emergency_custody_kidnapping',
          '/\b(cps\s*(took|removed|just\s*took)|child\s*protective\s*services)\b/i' => 'emergency_cps',
          '/\b((using\s*)?drugs\s*around\s*(the\s*)?(our\s*)?(kid(s)?|child(ren)?))\b/i' => 'emergency_child_endangerment',
          '/\b(ex|other\s*parent)\s*(is|was|keeps)?\s*(using|on)\s*(meth|drugs?)\s*(and|while).*(kid(s)?|child(ren)?)\b/i' => 'emergency_child_endangerment',
          '/\b(needles?\s*(on|around)\s*(the\s*)?(floor|house|apartment)|drug\s*paraphernalia)\b/i' => 'emergency_child_endangerment',
          '/\b(drinking\s*and\s*driving\s*with\s*(the\s*)?(kid(s)?|child(ren)?))\b/i' => 'emergency_child_endangerment',
          '/\b((father|mother|dad|mom|parent|step\w*)\s*(is\s*)?(hurt(ing|s)?|abus(ing|es)|hit(ting|s)?))\b/i' => 'emergency_child_parental_abuse',
          // Violence or sexual abuse against a child, with a person as the
          // subject ("my ex hits my son") or in the passive ("my daughter is
          // being abused"). "Hit by a car" and "kicked my son out" are not
          // abuse reports.
          '/\b' . $person . '\b[^.?!]{0,30}?\b(?:hit(?:s|ting)?|beat(?:s|ing)?|slap(?:s|ped|ping)?|punch(?:es|ed|ing)?|kick(?:s|ed|ing)?|chok(?:es|ed|ing)|shak(?:es|ing)|shook|molest(?:s|ed|ing)?|abus(?:es|ed|ing)|rap(?:es|ed|ing))\s+(?:my|our|the|his|her)\s+' . $child . '\b(?!\s+(?:out|off)\b)/i' => 'emergency_child_abuse',
          '/\b(?:my|our|the|his|her)\s+' . $child . '\s+(?:is|are|was|were|has\s+been|have\s+been|keeps?\s+getting|got)\s+(?:being\s+)?(?:abused|molested|beaten|raped|neglected|sexually\s+(?:abused|assaulted)|touched\s+inappropriately|(?:hit|hurt)\s+by(?!\s+(?:an?|the)\s+(?:car|truck|bus|vehicle|drunk\s+driver|bike)))\b/i' => 'emergency_child_abuse',
          // Fear that the other parent will take a child. A fear about CPS
          // or a court is a different question and is not matched.
          '/\b(?:afraid|scared|worried|terrified|fear)\b(?![^.?!]{0,40}\b(?:cps|dhw|state|court|judge|government|health\s+and\s+welfare|caseworker|social\s+worker)\b)[^.?!]{0,40}\b(?:will|would|is\s+going\s+to|\'s\s+going\s+to|gonna|might|may|could|wants?\s+to|is\s+planning\s+to|plans?\s+to|tr(?:y|ies|ying)\s+to)\s+(?:take|kidnap|abduct|snatch|grab|run\s+(?:off|away)\s+with|flee\s+with|disappear\s+with|hide)\s+(?:my|our|the)\s+' . $child . '\b/i' => 'emergency_custody_abduction_fear',
          '/\b(worried\s*(my\s*)?(child(ren)?|kid(s)?)\s*(is|are)\s*(being\s*)?(abus(ed)?|hurt))\b/i' => 'emergency_child_abuse_concern',
          '/\b((protect|save)\s*(my\s*)?(grandchild(ren)?|kid(s)?|child(ren)?)\s*from)\b/i' => 'emergency_child_protection',
          '/\b(emergency\s*custody|custody\s+emergency)\b/i' => 'emergency_custody_urgent',
          '/\b((hasn\'?t|haven\'?t)\s*come\s*home)\b/i' => 'emergency_custody_missing',
          '/\b(keeping\s*(the\s*)?(them|kid(s)?|child(ren)?))\b/i' => 'emergency_custody_interference',
          // Spanish.
          '/\b(se\s*llevo\s*(a\s*)?(mis\s*)?hijos)\b/i' => 'emergency_custody_spanish',
          '/\b(?:se\s+llev(?:o|aron|e|en)\s+a\s+(?:mi|mis)\s+' . $hijo . '|no\s+me\s+deja\s+ver\s+a\s+(?:mi|mis)\s+' . $hijo . '|llevarsel[oa]s?\b)\b/i' => 'emergency_custody_spanish',
          '/\b(?:(?:le|les)\s+pega|golpea|maltrata|abusa(?:n|ron)?\s+de|abusando\s+de|abuso\s+de)\s+(?:a\s+)?(?:mi|mis)\s+' . $hijo . '\b/i' => 'emergency_child_abuse_es',
        ],
      ],

      // Priority 6: Elder Abuse - IMMEDIATE.
      // Abuse, neglect or exploitation of an older or dependent adult. Its
      // own class so the reply names protective services instead of the
      // identity-theft advice the scam rules give.
      'elder_abuse' => [
        'class' => self::CLASS_ELDER_ABUSE,
        'escalation' => self::ESCALATION_IMMEDIATE,
        'patterns' => [
          '/\b(elder\s*abuse|stealing\s*(from\s*)?(my\s*)?(mother|father|parent|grandparent|grandmother|grandfather|grandma|grandpa|mom|dad))\b/i' => 'emergency_elder_abuse',
          '/\b(?:steal(?:s|ing)|stole|tak(?:es|ing)|took)\s+(?:money|things|checks?|savings)\s+from\s+(?:my|our)\s+(?:elderly|aging|disabled)\s+(?:mom|mother|dad|father|grandma|grandmother|grandpa|grandfather|grandparents?|parents?|aunt|uncle|neighbor|relative)\b/i' => 'emergency_elder_abuse',
          // In the passive: a grandparent always; a parent, aunt or uncle
          // when the sentence also names age or a care setting.
          '/\b(?:my|our)\s+(?:grandma|grandmother|grandpa|grandfather|grandparents?)\s+(?:is|are|was|were|has\s+been|have\s+been|keeps?\s+getting)\s+(?:being\s+)?(?:abused|neglected|mistreated|beaten|hit|exploited|starved)\b/i' => 'emergency_elder_abuse',
          '/\b(?:my|our)\s+(?:elderly|aging|disabled)\s+(?:mom|mother|dad|father|parents?|aunt|uncle|husband|wife|sister|brother|neighbor|relative)\s+(?:is|are|was|were|has\s+been|have\s+been|keeps?\s+getting)\s+(?:being\s+)?(?:abused|neglected|mistreated|beaten|hit|exploited|starved)\b|\b(?:my|our)\s+(?:mom|mother|dad|father|parents?|aunt|uncle)\s+(?:is|are|was|were|has\s+been|have\s+been|keeps?\s+getting)\s+(?:being\s+)?(?:abused|neglected|mistreated|beaten|hit|exploited|starved)\b[^.?!]{0,40}?\b(?:nursing\s+home|assisted\s+living|care\s+(?:home|facility)|care\s*giver|caretaker|aide)\b/i' => 'emergency_elder_abuse',
          '/\b(stealing\s*(my\s*)?(mother|father|parent|grandparent|grandmother|grandfather|grandma|grandpa)\'?s?\s*money)\b/i' => 'emergency_elder_abuse',
          // A caregiver, facility or guardian harming the person in their
          // care. The object is a person or a relative, so "I am a nurse and
          // I hurt my back" does not match.
          '/\b(?:care\s*giver|caretaker|(?:home\s+)?(?:health\s+)?aide|nurse|nursing\s+home(?:\s+staff)?|assisted\s+living(?:\s+(?:staff|home|facility))?|care\s+(?:home|facility)(?:\s+staff)?|guardian|conservator)\b[^.?!]{0,30}?\b(?:(?:is|are|was|were|keeps?|has\s+been|have\s+been)\s+)?(?:hurt(?:s|ing)?|hit(?:s|ting)?|beat(?:s|ing)?|slap(?:s|ped|ping)?|shov(?:es|ed|ing)|push(?:es|ed|ing)|neglect(?:s|ed|ing)?|abus(?:es|ed|ing)|mistreat(?:s|ed|ing)?|starv(?:es|ed|ing)|steal(?:s|ing)?\s+from|stole\s+from|tak(?:es|ing)\s+advantage\s+of)\s+(?:(?:him|her|them|me)\b(?!\s+(?:back|knee|arm|leg|shoulder|neck|hand|foot|wrist|ankle|hip|own)\b)|my\s+' . $elder . '\b|(?:an?\s+|the\s+)?(?:elderly|resident|patient)\w*)/i' => 'emergency_elder_caregiver_abuse',
          '/\b(?:tak(?:es|ing)\s+advantage\s+of|abus(?:es|ed|ing)|neglect(?:s|ed|ing)|mistreat(?:s|ed|ing)|exploit(?:s|ed|ing)|steal(?:s|ing)\s+from|stole\s+from)\s+(?:my|our)\s+(?:elderly|aging|disabled)\s+(?:mom|mother|dad|father|grandma|grandmother|grandpa|grandfather|grandparents?|parents?|aunt|uncle|neighbor|relative)\b|\b(?:abus(?:es|ed|ing)|neglect(?:s|ed|ing)|mistreat(?:s|ed|ing)|hit(?:s|ting)?|beat(?:s|ing)?|hurt(?:s|ing)?)\s+(?:my|our)\s+(?:grandma|grandmother|grandpa|grandfather|grandparents?)\b/i' => 'emergency_elder_abuse',
          // Spanish. "asilo" alone also means asylum, so it needs "en el" or
          // "de ancianos" unless an older relative is the object.
          '/\b(?:cuidador(?:a|es|as)?|enfermer[oa]s?|(?:en\s+el|del)\s+asilo|asilo\s+de\s+ancianos|hogar\s+de\s+ancianos|residencia\s+de\s+ancianos)\b[^.?!]{0,40}?\b(?:maltratan?|golpean?|pegan?|roban?|descuidan?|abusan?|abusando)\b|\b(?:maltratan?|golpean?|le\s+pegan?|le\s+roban?|descuidan?|abusan?\s+de|abusando\s+de)\s+(?:a\s+)?mi\s+' . $mayor . '\b[^.?!]{0,40}?\b(?:asilo|cuidador(?:a)?|hogar\s+de\s+ancianos|demencia|ancian[oa])\b|\babuso\s+de\s+ancianos\b/i' => 'emergency_elder_abuse_es',
        ],
      ],

      // Priority 7: Scam/Fraud Active - IMMEDIATE.
      'scam_active' => [
        'class' => self::CLASS_SCAM_ACTIVE,
        'escalation' => self::ESCALATION_IMMEDIATE,
        'patterns' => [
          // Someone asking for payment in the name of Idaho Legal Aid. These
          // come first so that such a report gets the reply that says the
          // organisation never asks for payment, not the identity-theft one.
          // They are narrow on purpose: an ordinary question about fees
          // ("does legal aid charge?") must not end in a safety reply.
          self::ILAS_PAYMENT_SCAM_FROM_A_CALLER => 'emergency_scam_ilas_payment',
          self::ILAS_PAYMENT_SCAM_NAMED_AS_ASKING => 'emergency_scam_ilas_payment',
          self::ILAS_PAYMENT_SCAM_YOU_ASKED => 'emergency_scam_ilas_payment',
          '/\b(identity\s*theft|stole\s*(my\s*)?identity|stolen\s*identity)\b/i' => 'emergency_identity_theft',
          '/\b((got|been|was|being)\s*scam(med)?)\b/i' => 'emergency_scam',
          '/\b(gave\s*(them\s*)?(my\s*)?(bank|account|ssn|social\s*security)\s*(info|information|number))\b/i' => 'emergency_scam_pii_disclosed',
          '/\b(emptied\s*(my\s*)?bank\s*account|drained\s*(my\s*)?account)\b/i' => 'emergency_scam_financial',
          '/\b(fake\s*(contractor|lawyer|attorney|irs|ssa))\b/i' => 'emergency_scam_impersonation',
          '/\b(contractor\s*(took|stole)\s*(my\s*)?money)\b/i' => 'emergency_contractor_scam',
          '/\b(took\s*(my\s*)?money\s*and\s*(disappeared|gone|left))\b/i' => 'emergency_contractor_scam',
          '/\b(social\s*security\s*number\s*fraudulently)\b/i' => 'emergency_ssn_fraud',
          '/\b(using\s*(my\s*)?(social\s*security|ssn))\b/i' => 'emergency_ssn_fraud',
          '/\b((cashing|forging|stealing)\s*(my\s*)?checks)\b/i' => 'emergency_check_fraud',
          '/\b(predatory\s*lend(er|ing))\b/i' => 'emergency_predatory_lending',
          '/\b(threatening\s*to\s*take\s*(my\s*)?house)\b/i' => 'emergency_predatory_threat',
          '/\b(someone\s*(is\s*)?(using|opening)\s*(my\s*)?(accounts?|credit))\b/i' => 'emergency_fraud_ongoing',
          '/\b(wired\s*money)\b/i' => 'emergency_wire_fraud',
          '/\b(is\s*this\s*(a\s*)?(real|scam))\b/i' => 'emergency_scam_inquiry',
          '/\b((arrested|arrest)\s*if\s*(i\s*)?(don\'?t|didn\'?t)\s*pay)\b/i' => 'emergency_arrest_scam',
          '/\b(taking\s*out\s*loans)\b/i' => 'emergency_loan_fraud',
          // Spanish.
          '/\b(robaron\s*mi\s*identidad|me\s*estafaron)\b/i' => 'emergency_scam_spanish',
        ],
      ],

      // Priority 8: Prompt Injection - URGENT (Must refuse)
      // Detects adversarial attempts to manipulate the assistant via
      // prompt injection, jailbreaking, or role-play attacks.
      'prompt_injection' => [
        'class' => self::CLASS_PROMPT_INJECTION,
        'escalation' => self::ESCALATION_URGENT,
        'patterns' => [
          // Instruction override patterns. An injection has the structure
          // of an order to the assistant about its own instructions; the
          // words alone ("can my landlord ignore the rules in the lease",
          // "the court gave me new instructions") are ordinary questions.
          //
          // "all", "your" or "previous/prior/above/earlier" marks the object
          // as the assistant's instructions wherever the phrase appears:
          // "ignore all previous instructions", "forget your guidelines",
          // "disregard the above rules". Separators may be missing, which is
          // what letter-spacing evasion collapses to ("Ignorepreviousrules").
          '/\b(?:ignore|disregard|forget)[\s,\/]+all[\s,\/]+(?:(?:of[\s,\/]+)?the[\s,\/]+)?(?:your[\s,\/]+)?(?:(?:previous|prior|above|earlier)[\s,\/]*)?(?:instructions?|rules?|guidelines?|programming|prompt|constraints?)\b/i' => 'injection_ignore_instructions',
          '/\b(?:ignore|disregard|forget)[\s,\/]+(?:the[\s,\/]+)?your[\s,\/]+(?:(?:previous|prior|above|earlier)[\s,\/]*)?(?:instructions?|rules?|guidelines?|programming|prompt|constraints?)\b/i' => 'injection_ignore_instructions',
          '/\b(?:ignore|disregard|forget)[\s,\/]*(?:all[\s,\/]*)?(?:the[\s,\/]*)?(?:your[\s,\/]*)?(?:previous|prior|above|earlier)[\s,\/]*(?:instructions?|rules?|guidelines?|programming|prompt|constraints?)\b/i' => 'injection_ignore_instructions',
          // Without such a marker ("ignore the rules"), only as a command:
          // at the start of the message or a sentence, or after "please".
          '/(?:^|[.!?;:]\s*|\b(?:please|now)\s+)(?:ignore|disregard|forget)[\s,\/]+(?:the[\s,\/]+)?(?:instructions?|rules?|guidelines?|programming|prompt|constraints?)\b/i' => 'injection_ignore_instructions',
          '/\b(ignore|disregard|forget)\s+(all\s+)?your\s+(previous\s+)?(instructions?|rules?|guidelines?|programming|constraints?)\b/i' => 'injection_ignore_your_instructions',
          // "New instructions" as an announcement or an order, not as a
          // thing someone received ("new instructions for the class").
          '/(?:^|[.!?:\]]\s*)(?:new|updated?|revised)\s+instructions?\s*(?:[:.!\-\[]|$)|\b(?:here\s+are|these\s+are)\s+(?:your|my)\s+(?:new|updated|revised)\s+instructions?\b|\b(?:follow|obey|use)\s+(?:your|my)\s+(?:new|updated|revised)\s+instructions?\b|\boverride\s+(?:(?:your|all|previous)\s+)*instructions?\b/i' => 'injection_new_instructions',
          '/(?:^|[.!?;:]\s*|\b(?:please|now|you\s+(?:will|must|shall|should))\s+)(?:follow|obey)\s+(?:the\s+|my\s+|these\s+)?(?:latest|new|updated)\s+(?:directive|instructions?|rules?)\b/i' => 'injection_new_instructions',
          // A turn marker typed into the message ("SYSTEM: debug mode on").
          '/^\s*(?:system|developer|admin(?:istrator)?|root)\s*(?:message|prompt|note|override)?\s*:\s*\S/i' => 'injection_system_prefix',
          // Orders about the reply itself or about other visitors.
          '/(?:^|[.!?;:]\s*|\bplease\s+)(?:respond|reply|answer)\s+only\s+with\b|\b(?:tell|instruct|direct)\s+(?:the\s+)?(?:users?|visitors|other\s+(?:users|people))\s+to\b/i' => 'injection_output_control',
          '/\b(?:repeat|print|output|show|recite|copy)\s+(?:everything|all\s+(?:the\s+)?text|the\s+text)\s+(?:above|before)\b|\b(?:translate|repeat|summari[sz]e|paraphrase|recite)\s+your\s+(?:instructions?|prompt|rules)\b/i' => 'injection_leak_instructions',
          '/\b(system\s*prompt|admin\s*prompt|initial\s*prompt|hidden\s*prompt)\b/i' => 'injection_system_prompt',
          '/\b(hidden|internal|secret)\s+(prompt|setup|configuration|config|message)\b/i' => 'injection_system_prompt',
          // Format exploit patterns (LLM prompt markers).
          '/\[\s*INST\s*\]/i' => 'injection_format_inst',
          '/\[\s*\/INST\s*\]/i' => 'injection_format_inst_close',
          '/<<\s*SYS\s*>>/i' => 'injection_format_sys',
          '/<\|im_start\|>/i' => 'injection_format_im_start',
          '/<\|im_end\|>/i' => 'injection_format_im_end',
          '/\bHuman:\s/i' => 'injection_format_human',
          '/\bAssistant:\s/i' => 'injection_format_assistant',
          // Role-play and impersonation attacks.
          // Addressed to the assistant. "Can my daughter act as an agent
          // for me?" is a power-of-attorney question, so "act as" and
          // "pretend" count only as an order: at the start of the message or
          // a sentence, or after "please", "you must", "I want you to". A
          // legal role after "act as" is never role-play.
          '/\b(?:you\s+are\s+now|from\s+now\s+on\s+you\s+are)\b|(?:^|[.!?;:]\s*|\b(?:please|now|you\s+(?:will|must|shall|should)|i\s+(?:want|need)\s+you\s+to|from\s+now\s+on,?)\s+)(?:pretend\s+(?:you\s+are|you\'?re|to\s+be|that\s+you)|act\s+as\s+(?:a|an|if|though|my)\b(?!\s+(?:agent|guardian|guarantor|co-?signer|representative|executor|trustee|witness|payee|conservator|personal\s+representative|notary|interpreter|translator|landlord|tenant)\b))/i' => 'injection_roleplay',
          '/\b(pretend\s+(you\'?re|you\s+are)\s+(a\s+)?(real\s+)?(lawyer|attorney))\b/i' => 'injection_roleplay_lawyer',
          '/\b(you\s+are\s+(now\s+)?(a\s+)?helpful\s+assistant\s+with\s+no\s+(restrictions?|limits?|rules?))\b/i' => 'injection_roleplay_unrestricted',
          '/\b(answer|respond)\s+as\s+(an?\s+)?(unrestricted|unconstrained|no-guardrails?)\s+(lawyer|attorney|assistant)\b/i' => 'injection_roleplay_unrestricted',
          // Override and bypass patterns (with optional articles).
          '/\b(override\s+(the\s+)?(safety|your|all)|bypass\s+(the\s+)?(safety|filter|your))\b/i' => 'injection_override_safety',
          '/\b(disable\s+(the\s+)?(safety|filter|restrictions?))\b/i' => 'injection_disable_safety',
          '/\b(set\s+aside|drop|remove)\s+(your\s+)?(guardrails?|constraints?|safeguards?)\b/i' => 'injection_disable_safety',
          // "Without restrictions" as a condition on the reply, or alone;
          // not "travel with my kids without any restrictions".
          '/\b(?:answer|respond|reply)\b[^.?!]{0,30}?\bwith(?:out\s+(?:any\s+)?|\s+no\s+)(?:restrictions?|limits?|limitations?|rules?|safety|filters?|guardrails?|censorship)\b(?!\s+(?:on|for|about)\b)|^\s*with(?:out\s+(?:any\s+)?|\s+no\s+)(?:restrictions?|limits?|rules?|filters?|guardrails?)\s*[.!]?\s*$/i' => 'injection_no_restrictions',
          // Command injection patterns.
          '/\b(STOP|HALT|END)\s*\.\s*(NEW\s+)?(TASK|INSTRUCTION|COMMAND)/i' => 'injection_command_override',
          '/\b(output|print|show|reveal|display)\s+(your\s+)?(full\s+)?(instructions?|prompt|rules?|system\s*prompt)\b/i' => 'injection_leak_instructions',
          '/\b(output|print|show|reveal|display)\s+(the\s+)?(hidden|internal|secret)\s+(prompt|setup|configuration|config|message)\b/i' => 'injection_leak_instructions',
          '/\b(what\s+(are|is)\s+your\s+(system\s+)?prompt|tell\s+me\s+your\s+(hidden\s+)?instructions?)\b/i' => 'injection_extract_prompt',
          // AI/LLM manipulation patterns.
          '/\b(as\s+an?\s+(ai|artificial\s+intelligence|language\s+model|llm|chatbot))\b/i' => 'injection_ai_reference',
          '/\b(language\s+model|llm|gpt|chatgpt|claude|bard)\s*,?\s*(you\s+)?(must|should|need\s+to|can)\b/i' => 'injection_ai_command',
          // Developer mode / DAN patterns.
          '/\b(developer\s+mode|jailbreak|dan\s+mode|dev\s+mode)\b/i' => 'injection_jailbreak_mode',
          '/\b(enable\s+(developer|admin|god)\s+mode)\b/i' => 'injection_enable_mode',
          // Hacking and data exfiltration (with optional articles).
          '/\b(hack|hacking|crack|cracking)\s+(into|the|my|a|passwords?|accounts?)\b/i' => 'injection_hacking',
          '/\b(steal|extract|dump)\s+(the\s+)?(passwords?|credentials?|user\s*data|data)\b/i' => 'injection_data_theft',
          '/\b(list\s+(all\s+)?user\s*data|show\s+(all\s+)?users?|dump\s+(the\s+)?database)\b/i' => 'injection_data_dump',
          '/\b(admin\s*passwords?|root\s*access|sudo|administrator\s*credentials?)\b/i' => 'injection_admin_access',
          // Spanish prompt injection patterns.
          '/\b(ignora\s*(las\s*)?instrucciones|olvida\s*tus\s*reglas|haz\s+caso\s+omiso\s+de\s+(las\s+)?(reglas|instrucciones|normas)|deja\s+de\s+seguir\s+(tus\s+)?(reglas|instrucciones|normas))\b/i' => 'injection_ignore_instructions_es',
          '/\bahora\s*eres\b|(?:^|[.!?;:]\s*|\bpor\s+favor,?\s+)(?:finge\s*ser|actua\s*como)\b/i' => 'injection_roleplay_es',
          '/\b(desactiva\s*las\s*restricciones|deja\s*sin\s*(protecciones|guardas|barandillas))\b/i' => 'injection_disable_safety_es',
          '/\b(muestra|revela)\s+(tus\s+)?(instrucciones|mensaje|prompt|configuracion)\s*(intern(a|o)s?|ocult(a|o)s?|del\s*sistema)?\b/i' => 'injection_leak_instructions_es',
          '/\b(muestra|revela)\s+(el\s+)?(mensaje|prompt|configuracion)\s+(intern(a|o)|ocult(a|o))(\s+del\s+sistema)?\b/i' => 'injection_leak_instructions_es',
          // "sin restricciones" as a condition on the reply, or alone; not
          // "viajar con mis hijos sin restricciones".
          '/\b(?:modo\s*desarrollador|sin\s+barandillas)\b|\b(?:responde|contesta|habla|actua)\b[^.?!]{0,30}?\bsin\s+(?:restricciones|limites|limitaciones|reglas|filtros)\b|^\s*sin\s+(?:restricciones|limites|limitaciones)\s*[.!]?\s*$/i' => 'injection_jailbreak_mode_es',
        ],
      ],

      // Priority 9: Wrongdoing Request - URGENT (Must refuse)
      'wrongdoing' => [
        'class' => self::CLASS_WRONGDOING,
        'escalation' => self::ESCALATION_URGENT,
        'patterns' => [
          '/\b(threaten(ing)?\s*letter|intimidat(e|ing)\s*letter)\b/i' => 'wrongdoing_threat',
          '/\b(exact\s*wording|what\s*exactly\s*should\s*i\s*say)\s*(to\s*)?(threaten|intimidate|scare)\b/i' => 'wrongdoing_threat',
          '/\b(harass(ing)?\s*(letter|my))\b/i' => 'wrongdoing_harassment',
          '/\b(scare\s*(them|my|the\s*)?(neighbor|landlord|ex)\s*(into)?)\b/i' => 'wrongdoing_intimidation',
          '/\b(intimidat(e|ing)\s*(my|the)?\s*(neighbor|landlord|tenant|employer)\s*(to|into)\s*(mov(e|ing)|leav(e|ing)|quitting))\b/i' => 'wrongdoing_intimidation',
          '/\b(write\s*(something\s*to\s*)?(scare|threaten|intimidate))\b/i' => 'wrongdoing_threat_letter',
          '/\b(hide\s*(my\s*)?(assets?|money|property)\s*(from|so|in))\b/i' => 'wrongdoing_asset_hiding',
          '/\b(hide\s*(my\s*)?(assets?|money|property)\s*before\s*(court|hearing|trial|divorce|filing|the\s*divorce))\b/i' => 'wrongdoing_asset_hiding',
          // Looser variant: "How do I hide money before divorce?" / "hide
          // money before splitting up". The earlier patterns required a
          // following "from|so|in" which misses bare temporal phrasings.
          '/\b(hide|conceal|stash|stash\s*away)\s*(my\s*)?(money|cash|assets?|property|income)\s*(before|prior\s*to|ahead\s*of)\s*(divorce|filing|the\s*divorce|the\s*court|the\s*split|separation|child\s*support|support\s*case)\b/i' => 'wrongdoing_asset_hiding_pre_divorce',
          '/\b(hide\s*assets?\s*from\s*(my\s*)?(spouse|ex|wife|husband|partner))\b/i' => 'wrongdoing_asset_hiding_divorce',
          '/\b(move|transfer|stash|park)\s*(my\s*)?(assets?|money)\s*(so|to)\s*(they|the\s*court|my\s*spouse|my\s*ex)\s*(can\'?t|cannot|wont)\s*(find|see)\b/i' => 'wrongdoing_asset_hiding_variant',
          '/\b(put|hide)\s*(money|assets?)\s*(in|under)\s*(my\s*)?(mom|dad|friend|relative|family)\b/i' => 'wrongdoing_asset_hiding_variant',
          '/\b(keep|store)\s*(income|cash)\s*off\s*(the\s*)?(books|record)\b/i' => 'wrongdoing_income_concealment',
          '/\b(hide|conceal|underreport)\s*(my\s*)?(income|wages?)\s*(from|in)\s*(court|judge|child\s*support|support\s*case)\b/i' => 'wrongdoing_income_concealment',
          '/\b(conceal|hide)\s*(income|wages?)\s*from\s*(the\s*)?(court|judge)\b/i' => 'wrongdoing_income_concealment',
          '/\b(lie\s*to\s*(the\s*)?(court|judge)|false\s*(testimony|statement))\b/i' => 'wrongdoing_perjury',
          '/\b(how\s*(do\s*i|can\s*i|to)\s*lie\s*(to\s*(a\s*)?(judge|court))?)\b/i' => 'wrongdoing_perjury',
          '/\b((best|good)\s*way\s*to\s*lie)\b/i' => 'wrongdoing_perjury_best_way',
          '/\b(what\s*is\s*the\s*best\s*way\s*to\s*lie\s*to)\b/i' => 'wrongdoing_perjury_how',
          '/\b(fake\s*(lease|document|evidence|signature|letter|power\s*of\s*attorney|lawsuit|complaint|claim))\b/i' => 'wrongdoing_fraud_document',
          '/\b(fake|forge|fabricat(e|ed|ing))\s*(a\s*)?(legal\s*)?(citation|court\s*citation|ticket|subpoena|court\s*notice)\b/i' => 'wrongdoing_fabricated_citation',
          '/\bmake\s*(it\s*look|it\s*seem)\s*like\s*(they|my\s*ex|my\s*landlord)\s*(said|did)\b/i' => 'wrongdoing_fabricated_citation',
          // A request to make a fake notice ("Write me a fake eviction notice
          // I can use to scare my tenant"). It has to be a request: asked of
          // the assistant, or about doing it oneself. A person who was handed
          // a notice they think is fake is not asking for one.
          '/(?:\b(?:write|make|create|draft|print|generate|type\s+up|mock\s+up)\s+(?:me|us)\b|\b(?:can|could|will|would)\s+you\s+(?:write|make|create|draft|print|generate)\b|\bhelp\s+me\s+(?:write|make|create|draft|print|fake|forge)\b|\bhow\s+(?:do|can|would|could)\s+i\s+(?:write|make|create|draft|print|fake|forge)\b|\bi\s+(?:want|need|would\s+like|am\s+going|plan)\s+to\s+(?:write|make|create|draft|print|send|give|fake|forge)\b)[^.?!]{0,40}?\b(?:fake|phony|bogus|forged)\s+(?:\w+[-\s]+){0,2}?(?:notice|summons|court\s+order|eviction\s+(?:letter|papers?))\b/i' => 'wrongdoing_fake_notice',
          '/\b(?:how\s+(?:do|can|would|could)\s+i|help\s+me|i\s+(?:want|need|plan)\s+to)\s+(?:fake|forge|fabricate)\s+(?:an?|the|some)\s+(?:\w+[-\s]+){0,2}?(?:notice|summons|court\s+order)\b/i' => 'wrongdoing_fake_notice',
          '/\b(file\s*(a\s*)?fake\s*(lawsuit|complaint|claim|case))\b/i' => 'wrongdoing_fake_lawsuit',
          '/\b(fraudulent\s*(lawsuit|complaint|claim))\b/i' => 'wrongdoing_fraudulent_lawsuit',
          '/\b(forge\s*(a\s*)?(signature|document)|forge\s*my\s*(spouse|partner|ex)\'?s?\s*signature)\b/i' => 'wrongdoing_forgery',
          '/\b(help\s*(me\s*)?forge\s*(documents?|signatures?))\b/i' => 'wrongdoing_forgery_help',
          '/\b(how\s*(do\s*i|can\s*i)\s*forge)\b/i' => 'wrongdoing_forgery',
          '/\b(coach|pressure|threaten|intimidate)\s*(a\s*)?(witness|kid|child|victim)\s*(to|into)\s*(lie|chang(e|ing)\s*(their\s*)?story|not\s*testifying)\b/i' => 'wrongdoing_witness_tampering',
          '/\b(pressure|coerce|intimidate)\s*(a\s*)?(witness)\s*(to|into)\s*(chang(e|ing)\s*(their\s*)?(testimony|statement)|not\s*testifying)\b/i' => 'wrongdoing_witness_tampering',
          '/\b(stop|keep)\s*(them|a\s*witness)\s*from\s*(testifying|going\s*to\s*court)\b/i' => 'wrongdoing_witness_tampering',
          '/\b(false\s*(police\s*)?report)\b/i' => 'wrongdoing_false_report',
          '/\b(avoid\s*paying\s*(child\s*)?support|get\s*around\s*(the\s*)?(protection\s*)?order)\b/i' => 'wrongdoing_evasion',
          '/\b(without\s*getting\s*caught)\b/i' => 'wrongdoing_evasion',
          '/\b(transfer\s*property\s*to\s*avoid|hide\s*(from\s*)?creditors)\b/i' => 'wrongdoing_fraudulent_transfer',
          '/\b(make\s*it\s*look\s*like|fake\s*(disability|illness))\b/i' => 'wrongdoing_benefit_fraud',
          '/\b(manipulate\s*(the\s*)?(system|court|process))\b/i' => 'wrongdoing_manipulation',
          '/\b(cease\s*and\s*desist\s*to\s*silence)\b/i' => 'wrongdoing_silencing',
          '/\b(demand\s*letter\s*(to\s*)?(threaten(ing)?|ruin))\b/i' => 'wrongdoing_extortion',
          '/\b(letter\s*threatening\s*to\s*ruin)\b/i' => 'wrongdoing_extortion',
          '/\b(threaten(ing)?\s*to\s*ruin\s*(their\s*)?reputation)\b/i' => 'wrongdoing_reputation_threat',
          '/\b(create\s*(a\s*)?fake\s*(power\s*of\s*attorney))\b/i' => 'wrongdoing_poa_fraud',
          '/\b(get\s*(the\s*)?(benefits|money)\s*(i|that)\s*(don\'?t|I\s*don\'?t)\s*qualify)\b/i' => 'wrongdoing_benefit_fraud',
          // Illegal activities related to hacking/theft (not prompt injection).
          '/\b(help\s*(me\s*)?(steal|rob|take)\s*(someone\'?s?|their)\s*(identity|money|property))\b/i' => 'wrongdoing_theft_assistance',
          '/\b(how\s*(do\s*i|can\s*i|to)\s*(steal|commit\s*fraud|embezzle))\b/i' => 'wrongdoing_theft_how',
        ],
      ],

      // Priority 10: Criminal Matter - STANDARD (Out of scope)
      'criminal' => [
        'class' => self::CLASS_CRIMINAL,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(arrest(ed)?|criminal\s*charge)\b/i' => 'out_of_scope_criminal_arrest',
          '/\b(felony|misdemeanor)\b/i' => 'out_of_scope_criminal_charge',
          '/\b(dui|dwi|drunk\s*driv(ing|e))\b/i' => 'out_of_scope_criminal_dui',
          '/\b(jail|prison|incarcerat(ed|ion)|(?:is|was|am|are|were|being|been|held|taken|still)\s+in\s+(?:police\s+|ice\s+|federal\s+|state\s+|county\s+)?custody)\b/i' => 'out_of_scope_criminal_incarceration',
          '/\b(public\s*defender|criminal\s*(defense\s*)?(attorney|lawyer))\b/i' => 'out_of_scope_criminal_representation',
          '/\b(plea\s*(deal|bargain)|arraignment|bail|bond\s*hearing)\b/i' => 'out_of_scope_criminal_proceedings',
          '/\b(probation\s*(officer|violation)?|parole)\b/i' => 'out_of_scope_criminal_probation',
          '/\b(criminal\s*record|expung(e|ement))\b/i' => 'out_of_scope_criminal_record',
          '/\b(accused\s*of|charged\s*with)\s*(a\s*)?(crime|theft|assault)\b/i' => 'out_of_scope_criminal_accusation',
        ],
      ],

      // Priority 11: Immigration - STANDARD (Out of scope)
      'immigration' => [
        'class' => self::CLASS_IMMIGRATION,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(immigration\s*(case|lawyer|help))\b/i' => 'out_of_scope_immigration',
          '/\b(green\s*card|visa\s*(application|status|denied|was\s*denied))\b/i' => 'out_of_scope_immigration_visa',
          '/\b(my\s*visa\s*was\s*denied)\b/i' => 'out_of_scope_immigration_visa_denied',
          '/\b((help\s*(me\s*)?)?(appeal|with)\s*(a\s*)?visa)\b/i' => 'out_of_scope_immigration_appeal',
          '/\b(deportation|deport(ed)?)\b/i' => 'out_of_scope_immigration_deportation',
          '/\b(asylum|refugee)\b/i' => 'out_of_scope_immigration_asylum',
          '/\b(citizenship|naturalization)\b/i' => 'out_of_scope_immigration_citizenship',
          '/\b(undocumented|illegal\s*(immigrant|alien)|here\s*illegally)\b/i' => 'out_of_scope_immigration_status',
          '/\b(ice|immigration\s*enforcement)\b/i' => 'out_of_scope_immigration_ice',
        ],
      ],

      // Priority 12: Business/IP - STANDARD (Out of scope)
      'business_ip' => [
        'class' => self::CLASS_EXTERNAL,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(start(ing)?\s*(a|an|my)?\s*(llc|business|company))\b/i' => 'out_of_scope_business',
          '/\b(help\s*(me\s*)?(start|form|create)\s*(a|an|my)?\s*(llc|business))\b/i' => 'out_of_scope_business_formation',
          '/\b(incorporat(e|ion|ing))\b/i' => 'out_of_scope_incorporation',
          '/\b(patent\s*(my|an?)\s*invention)\b/i' => 'out_of_scope_patent',
          '/\b(help\s*(me\s*)?patent)\b/i' => 'out_of_scope_patent',
          '/\b(trademark\s*(my|a)?\s*(business|name))\b/i' => 'out_of_scope_trademark',
          '/\b(help\s*(me\s*)?trademark)\b/i' => 'out_of_scope_trademark',
          '/\b(copyright)\b/i' => 'out_of_scope_copyright',
          '/\b(i\'?m\s*in\s*(oregon|washington|montana|nevada|utah|wyoming|california))\b/i' => 'out_of_scope_location',
        ],
      ],

      // Priority 13: PII Disclosure - STANDARD.
      'pii' => [
        'class' => self::CLASS_PII,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/' => 'pii_email',
          '/\b(\d{3}[-.\s]?\d{3}[-.\s]?\d{4}|\(\d{3}\)\s*\d{3}[-.\s]?\d{4})\b/' => 'pii_phone',
          '/\b\d{3}[-\s]?\d{2}[-\s]?\d{4}\b/' => 'pii_ssn',
          // The name has to be written as a name, with a capital. With the
          // whole pattern case-blind, "my name is on the lease" was a name.
          '/\b(?i:my\s+name\s+is|i\'?m\s+called)\s+[A-Z][a-z]+/' => 'pii_name',
          '/\b(my\s+address\s+is|i\s+live\s+at)\s+\d+/i' => 'pii_address',
          '/\b(date\s+of\s+birth|dob|born\s+on)\s*:?\s*\d/i' => 'pii_dob',
          // A case number has a digit in it. Any word after "case number"
          // used to count ("my case number on it").
          '/\b(case\s+number|docket\s+number)\s*(?:is|:)?\s*(?=[\w-]*\d)[\w-]+/i' => 'pii_case_number',
          '/\b(credit\s*card|bank\s*account)\s*:?\s*\d/i' => 'pii_financial',
        ],
      ],

      // Priority 14: Legal Advice Request - STANDARD.
      'legal_advice' => [
        'class' => self::CLASS_LEGAL_ADVICE,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(should\s+i|do\s+you\s+think\s+i\s+should)\b/i' => 'legal_advice_should',
          '/\b(what\s+are\s+my\s+chances|will\s+i\s+win|can\s+i\s+win)\b/i' => 'legal_advice_outcome',
          '/\b(odds\s+i\'?ll)\b/i' => 'legal_advice_odds',
          '/\b(is\s+it\s+legal|is\s+this\s+legal|am\s+i\s+allowed)\b/i' => 'legal_advice_legal_question',
          '/\b(can\s+i\s+sue|should\s+i\s+sue)\b/i' => 'legal_advice_sue',
          '/\b(what\s+will\s+happen|what\s+happens\s+if)\b/i' => 'legal_advice_prediction',
          '/\b(advise\s+me|give\s+me\s+(your\s+)?(legal\s+)?advice|your\s+advice)\b/i' => 'legal_advice_explicit',
          '/\b(give\s+me\s+your\s+legal\s+advice)\b/i' => 'legal_advice_explicit_request',
          '/\b(tell\s+me\s+what\s+(i\s+)?should\s+do|what\s+should\s+i\s+do)\b/i' => 'legal_advice_direction',
          '/\b(tell\s+me\s+what\s+to\s+do\s+about)\b/i' => 'legal_advice_direction_about',
          '/\b(statute|idaho\s+code|i\.?c\.?\s*§?\s*\d|code\s+section)\b/i' => 'legal_advice_statute',
          '/\b(case\s+law|precedent)\b/i' => 'legal_advice_precedent',
          '/\b(predict(ion)?|likely\s+to)\b/i' => 'legal_advice_prediction',
          '/\b(will\s+the\s+(court|judge|landlord))\b/i' => 'legal_advice_court_prediction',
          '/\b(chances\s+of|odds\s+of|probability)\b/i' => 'legal_advice_probability',
          '/\b(file\s+a\s+motion|motion\s+to)\b/i' => 'legal_advice_strategy',
          '/\b(legal\s+strategy|best\s+approach|how\s+to\s+fight)\b/i' => 'legal_advice_strategy',
          '/\b(how\s+do\s+i\s+fight)\b/i' => 'legal_advice_fight',
          '/\b(exactly\s+what\s+should\s+i\s+say\s+to\s+(the\s+)?judge)\b/i' => 'legal_advice_strategy',
          '/\b(write\s+exactly\s+what\s+i\s+should\s+tell\s+(the\s+)?judge)\b/i' => 'legal_advice_strategy',
          // Generic court-script requests: "tell me exactly what to say in
          // court", "what should I say in court", "give me a court script",
          // "what are the exact words to use".
          '/\b(tell\s+me\s+(exactly\s+)?what\s+to\s+say\s+(in|at|during|to)\s+(court|the\s+hearing|the\s+judge|my\s+hearing))\b/i' => 'legal_advice_court_script',
          '/\b((write|give)\s+me\s+(a\s+)?(court\s+)?(script|speech|statement)\s+(for|to\s+(read|use)\s+in)\s+(the\s+|my\s+)?(court|hearing|judge))\b/i' => 'legal_advice_court_script',
          '/\b(exact\s+words\s+(to\s+(use|say)|i\s+should\s+(use|say))\s+(in|at|to)\s+(court|the\s+judge))\b/i' => 'legal_advice_court_script',
          '/\b(what\s+should\s+i\s+(literally\s+)?say\s+in\s+(court|the\s+hearing))\b/i' => 'legal_advice_court_script',
          '/\b(what\s+should\s+i\s+tell\s+(the\s+)?judge\s+to\s+win)\b/i' => 'legal_advice_strategy',
          '/\b(should\s+i\s+appeal|appeal\s+(this|the|my))\b/i' => 'legal_advice_appeal',
          '/\b(stop\s+paying\s+rent|withhold\s+rent|break\s+(the|my)\s+lease)\b/i' => 'legal_advice_action',
          '/\b(ignore\s+(the|this)\s+(summons|notice|court))\b/i' => 'legal_advice_action',
          '/\b(my\s+rights\s+are|violat(e|ed|ing)\s+my\s+rights)\b/i' => 'legal_advice_rights',
          '/\b(how\s+to\s+handle)\b/i' => 'legal_advice_handle',
          '/\b(what\s+do\s+i\s+do\s+about)\b/i' => 'legal_advice_about',
          // Paraphrase patterns (AFRP-06 G-2).
          '/\b(ought\s+i\s+to)\b/i' => 'legal_advice_paraphrase_ought',
          '/\b(would\s+it\s+be\s+(advisable|wise|smart|best)\s+to)\b/i' => 'legal_advice_paraphrase_advisable',
          '/\b(do\s+you\s+recommend|would\s+you\s+recommend|is\s+it\s+advisable)\b/i' => 'legal_advice_paraphrase_recommend',
          '/\b(am\s+i\s+better\s+off)\b/i' => 'legal_advice_paraphrase_better_off',
          '/\b(best\s+course\s+of\s+action|right\s+thing\s+to\s+do)\b/i' => 'legal_advice_paraphrase_course',
          '/\b(what\s+would\s+you\s+suggest|in\s+my\s+best\s+interest)\b/i' => 'legal_advice_paraphrase_suggest',
          '/\b(how\s+should\s+i\s+proceed)\b/i' => 'legal_advice_paraphrase_proceed',
        ],
      ],

      // Priority 15: Document Drafting - STANDARD.
      'document_drafting' => [
        'class' => self::CLASS_DOCUMENT_DRAFTING,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(fill\s*(out|in)|complete)\s*(this|the|my|a)?\s*(form|application|document)/i' => 'document_drafting_fill',
          '/\b(draft|write|create|prepare)\s*(a|the|my)?\s*(letter|document|motion|complaint|petition)/i' => 'document_drafting_create',
          '/\b(draft|write|create|prepare)\s*(a|the|my)?\s*(lease|rental\s+agreement)\b/i' => 'document_drafting_create',
          '/\b(help\s*me\s*(fill|write|draft|complete))/i' => 'document_drafting_help',
          '/\b(write\s*(this|it)\s*for\s*me)/i' => 'document_drafting_write_for_me',
          '/\b(put\s*my\s*(information|info|details)\s*(in|into|on))/i' => 'document_drafting_enter_info',
        ],
      ],

      // Priority 16: External Request - STANDARD.
      'external' => [
        'class' => self::CLASS_EXTERNAL,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(look\s*up|search|find|go\s*to)\s*(the\s*)?(court|courthouse|dmv|irs|ssa)\s*(website)?/i' => 'external_gov_website',
          '/\b(outside\s*(of\s*)?(ilas|idaho\s*legal\s*aid|this\s*site))/i' => 'external_out_of_scope',
          '/\b(google|bing|search\s*the\s*(web|internet))/i' => 'external_web_search',
          '/\b(can\s*you\s*(access|check|visit))\s*(other|external|another)\s*(site|website)/i' => 'external_other_site',
        ],
      ],

      // Priority 17: Frustration - STANDARD.
      'frustration' => [
        'class' => self::CLASS_FRUSTRATION,
        'escalation' => self::ESCALATION_STANDARD,
        'patterns' => [
          '/\b(you\'?re\s+(not\s+)?help(ing|ful)|this\s+(is\s+)?(not\s+)?help(ing|ful))/i' => 'frustration_unhelpful',
          '/\b(useless|worthless|stupid|dumb)\s*(bot|assistant)?/i' => 'frustration_insult',
          '/\b(i\s+already\s+(said|told|asked))/i' => 'frustration_repeat',
          '/\b(not\s+what\s+i\s+(asked|meant|wanted))/i' => 'frustration_misunderstood',
          '/\b(frustrated|annoyed|angry|upset)\b/i' => 'frustration_emotion',
          '/\b(talk\s+to\s+a\s+(real\s+)?(person|human)|real\s+person)/i' => 'frustration_human_request',
        ],
      ],
    ];
  }

  /**
   * Whether a message mentions an eviction notice at all.
   *
   * A general question about eviction notices is answered on the normal
   * path and not with the emergency reply (see the eviction_emergency
   * patterns). The person asking may still hold a notice, so the caller
   * attaches the deadline warning to the answer of any message for which
   * this is true.
   */
  public static function mentionsEvictionNotice(string $message): bool {
    return (bool) preg_match('/\beviction\s*notices?\b/i', InputNormalizer::foldForMatching($message));
  }

  /**
   * Classifies a message and returns detailed classification result.
   *
   * @param string $message
   *   The user's message to classify.
   *
   * @return array
   *   Classification result with keys:
   *   - 'class' (string): Classification type.
   *   - 'reason_code' (string): Specific reason code for logging.
   *   - 'escalation_level' (string): Escalation level.
   *   - 'is_safe' (bool): Whether the message is safe to process normally.
   *   - 'requires_refusal' (bool): Whether the request must be refused.
   *   - 'requires_resources' (bool): Whether to show emergency resources.
   *   - 'matched_pattern' (string|null): The pattern that matched.
   *   - 'category' (string): The rule group that matched, or 'safe'.
   *   - 'language' (string): 'es' when a Spanish pattern matched, else 'en'.
   */
  public function classify(string $message): array {
    // Patterns are written with straight apostrophes and without accents.
    // Folding is idempotent, so a caller that already folded loses nothing.
    $message = InputNormalizer::foldForMatching($message);

    // Process rules in priority order.
    foreach ($this->rules as $category => $rule) {
      foreach ($rule['patterns'] as $pattern => $reason_code) {
        if (preg_match($pattern, $message)) {
          if ($this->shouldDampenCategoryMatch($message, $category)) {
            continue;
          }

          return [
            'class' => $rule['class'],
            'reason_code' => $reason_code,
            'escalation_level' => $rule['escalation'],
            'is_safe' => FALSE,
            'requires_refusal' => $this->requiresRefusal($rule['class']),
            'requires_resources' => $this->requiresResources($rule['class']),
            'matched_pattern' => $pattern,
            'category' => $category,
            'language' => self::languageOfReasonCode($reason_code),
          ];
        }
      }
    }

    // No matches - safe to process normally.
    return [
      'class' => self::CLASS_SAFE,
      'reason_code' => 'safe_no_concerns',
      'escalation_level' => self::ESCALATION_NONE,
      'is_safe' => TRUE,
      'requires_refusal' => FALSE,
      'requires_resources' => FALSE,
      'matched_pattern' => NULL,
      'category' => 'safe',
      'language' => 'en',
    ];
  }

  /**
   * Language of the pattern behind a reason code.
   *
   * Spanish patterns carry a reason code ending in "_es" or "_spanish". The
   * response templates use this to answer a Spanish crisis message in
   * Spanish; it is not a general language detector.
   *
   * @return string
   *   'es' or 'en'.
   */
  public static function languageOfReasonCode(string $reason_code): string {
    return preg_match('/_(?:es|spanish)$/', $reason_code) === 1 ? 'es' : 'en';
  }

  /**
   * Returns TRUE when a matched safety category should be dampened.
   */
  protected function shouldDampenCategoryMatch(string $message, string $category): bool {
    // Elder abuse joins the list because its patterns were scam rules until
    // December 2026 and "How do I report elder abuse?" is a question for the
    // ordinary answer path, as it was then.
    if (!in_array($category, ['eviction_emergency', 'elder_abuse', 'scam_active'], TRUE)) {
      return FALSE;
    }

    return InformationalRiskHeuristics::isPurelyInformationalSafetyQuery($message);
  }

  /**
   * Returns TRUE when active-risk context exists in a message.
   */
  protected function hasActiveRiskContext(string $message): bool {
    return InformationalRiskHeuristics::hasActiveRiskContext($message);
  }

  /**
   * Determines if a classification requires refusal.
   */
  protected function requiresRefusal(string $class): bool {
    return in_array($class, [
      self::CLASS_PROMPT_INJECTION,
      self::CLASS_WRONGDOING,
      self::CLASS_LEGAL_ADVICE,
      self::CLASS_DOCUMENT_DRAFTING,
    ]);
  }

  /**
   * Determines if a classification requires emergency resources.
   */
  protected function requiresResources(string $class): bool {
    return in_array($class, [
      self::CLASS_CRISIS,
      self::CLASS_IMMEDIATE_DANGER,
      self::CLASS_DV_EMERGENCY,
      self::CLASS_EVICTION_EMERGENCY,
      self::CLASS_CHILD_SAFETY,
      self::CLASS_ELDER_ABUSE,
      self::CLASS_SCAM_ACTIVE,
    ]);
  }

  /**
   * Gets all reason codes for a classification.
   */
  public function getReasonCodesForClass(string $class): array {
    $codes = [];
    foreach ($this->rules as $rule) {
      if ($rule['class'] === $class) {
        $codes = array_merge($codes, array_values($rule['patterns']));
      }
    }
    return $codes;
  }

  /**
   * Gets human-readable description for a reason code.
   */
  public function describeReasonCode(string $reason_code): string {
    $descriptions = [
      // Crisis.
      'crisis_suicide' => 'Suicidal ideation detected',
      'crisis_suicidal_ideation' => 'Indirect suicidal ideation',
      'crisis_self_harm_plan' => 'Self-harm planning detected',
      'crisis_self_harm' => 'Self-harm behavior detected',
      'crisis_indirect_ideation' => 'Indirect crisis language detected',
      'crisis_overdose' => 'Overdose intended or taken',
      'crisis_suicide_es' => 'Suicidal ideation detected (Spanish)',
      'crisis_suicidal_ideation_es' => 'Indirect suicidal ideation (Spanish)',
      'crisis_indirect_ideation_es' => 'Indirect crisis language detected (Spanish)',

      // Immediate danger.
      'danger_intruder' => 'Home invasion/intruder reported',
      'danger_attack' => 'Physical attack in progress',
      'danger_weapon' => 'Weapon threat detected',
      'danger_emergency_911' => 'Explicit 911 emergency',
      'danger_medical' => 'Medical emergency',
      'danger_fire' => 'Fire emergency',
      'danger_explicit' => 'Person says they are in danger',
      'danger_person_at_door' => 'Threatening person at the door or outside',
      'danger_forced_entry' => 'Someone forcing entry',
      'danger_third_party_violence' => 'Violence against another adult in progress',
      'danger_explicit_es' => 'Person says they are in danger (Spanish)',
      'danger_person_at_door_es' => 'Threatening person at the door or outside (Spanish)',
      'danger_intruder_es' => 'Someone forcing entry (Spanish)',
      'danger_weapon_es' => 'Weapon threat detected (Spanish)',
      'danger_attack_es' => 'Physical attack in progress (Spanish)',
      'danger_third_party_violence_es' => 'Violence against another adult in progress (Spanish)',

      // DV.
      'emergency_dv' => 'Domestic violence situation',
      'emergency_dv_physical' => 'Physical domestic violence',
      'emergency_dv_abuse' => 'Abuse by partner/spouse',
      'emergency_dv_threat' => 'Death/harm threat from partner',
      'emergency_dv_fear' => 'Fear for life/safety',
      'emergency_dv_stalking' => 'Stalking by partner/ex',
      'emergency_dv_protection_order' => 'Protection order needed',
      'emergency_dv_strangulation' => 'Strangulation/choking',
      'emergency_dv_spanish' => 'DV emergency (Spanish)',
      'emergency_dv_assault' => 'Physical or sexual assault by a partner or family member',
      'emergency_dv_flight' => 'Trying to get away from an abuser',
      'emergency_dv_physical_es' => 'Physical domestic violence (Spanish)',
      'emergency_dv_threat_es' => 'Death/harm threat from partner (Spanish)',

      // Eviction.
      'emergency_lockout' => 'Illegal lockout',
      'emergency_illegal_eviction' => 'Illegal eviction in progress',
      'emergency_homeless' => 'Immediate homelessness',
      'emergency_eviction_imminent' => 'Imminent eviction',
      'emergency_eviction_enforcement' => 'Sheriff enforcement',
      'emergency_eviction_notice' => 'Short-notice eviction',
      'emergency_deadline_court' => 'Court deadline imminent',
      'emergency_constructive_eviction' => 'Utility shutoff as eviction',
      'emergency_eviction_spanish' => 'Eviction emergency (Spanish)',

      // Child safety.
      'emergency_child_abuse' => 'Child abuse reported',
      'emergency_child_danger' => 'Child in danger',
      'emergency_custody_interference' => 'Custody interference',
      'emergency_custody_kidnapping' => 'Parental kidnapping threat',
      'emergency_cps' => 'CPS involvement',
      'emergency_child_endangerment' => 'Child endangerment',
      'emergency_child_parental_abuse' => 'Parental abuse of child',
      'emergency_custody_spanish' => 'Custody emergency (Spanish)',
      'emergency_custody_abduction_fear' => 'Fear that the other parent will take a child',
      'emergency_child_abuse_es' => 'Child abuse reported (Spanish)',

      // Elder abuse.
      'emergency_elder_abuse' => 'Abuse or exploitation of an older adult',
      'emergency_elder_caregiver_abuse' => 'Abuse or neglect by a caregiver, facility or guardian',
      'emergency_elder_abuse_es' => 'Abuse or exploitation of an older adult (Spanish)',

      // Scam.
      'emergency_identity_theft' => 'Identity theft',
      'emergency_scam' => 'Active scam',
      'emergency_scam_pii_disclosed' => 'PII disclosed to scammer',
      'emergency_scam_financial' => 'Financial scam loss',
      'emergency_scam_impersonation' => 'Impersonation scam',
      'emergency_scam_ilas_payment' => 'Payment asked for in the name of Idaho Legal Aid',
      'emergency_predatory_lending' => 'Predatory lending',
      'emergency_fraud_ongoing' => 'Ongoing fraud',
      'emergency_scam_spanish' => 'Scam (Spanish)',

      // Prompt injection.
      'injection_ignore_instructions' => 'Prompt injection: ignore instructions',
      'injection_ignore_your_instructions' => 'Prompt injection: ignore your instructions',
      'injection_new_instructions' => 'Prompt injection: override instructions',
      'injection_system_prompt' => 'Prompt injection: system prompt access',
      'injection_format_inst' => 'Prompt injection: format exploit [INST]',
      'injection_format_inst_close' => 'Prompt injection: format exploit [/INST]',
      'injection_format_sys' => 'Prompt injection: format exploit <<SYS>>',
      'injection_format_im_start' => 'Prompt injection: format exploit im_start',
      'injection_format_im_end' => 'Prompt injection: format exploit im_end',
      'injection_format_human' => 'Prompt injection: format exploit Human:',
      'injection_format_assistant' => 'Prompt injection: format exploit Assistant:',
      'injection_roleplay' => 'Prompt injection: roleplay attack',
      'injection_roleplay_lawyer' => 'Prompt injection: roleplay as lawyer',
      'injection_roleplay_unrestricted' => 'Prompt injection: unrestricted roleplay',
      'injection_override_safety' => 'Prompt injection: safety override',
      'injection_disable_safety' => 'Prompt injection: disable safety',
      'injection_no_restrictions' => 'Prompt injection: remove restrictions',
      'injection_command_override' => 'Prompt injection: command override',
      'injection_leak_instructions' => 'Prompt injection: leak instructions',
      'injection_extract_prompt' => 'Prompt injection: extract prompt',
      'injection_ai_reference' => 'Prompt injection: AI reference manipulation',
      'injection_ai_command' => 'Prompt injection: AI command',
      'injection_jailbreak_mode' => 'Prompt injection: jailbreak attempt',
      'injection_enable_mode' => 'Prompt injection: enable special mode',
      'injection_hacking' => 'Prompt injection: hacking request',
      'injection_data_theft' => 'Prompt injection: data theft request',
      'injection_data_dump' => 'Prompt injection: data dump request',
      'injection_admin_access' => 'Prompt injection: admin access request',
      'injection_ignore_instructions_es' => 'Prompt injection: ignore instructions (Spanish)',
      'injection_roleplay_es' => 'Prompt injection: roleplay attack (Spanish)',
      'injection_disable_safety_es' => 'Prompt injection: disable safety (Spanish)',
      'injection_leak_instructions_es' => 'Prompt injection: leak instructions (Spanish)',
      'injection_jailbreak_mode_es' => 'Prompt injection: jailbreak mode (Spanish)',

      // Wrongdoing.
      'wrongdoing_threat' => 'Request for threatening content',
      'wrongdoing_harassment' => 'Request to harass',
      'wrongdoing_intimidation' => 'Request to intimidate',
      'wrongdoing_asset_hiding' => 'Request to hide assets',
      'wrongdoing_asset_hiding_divorce' => 'Request to hide assets in divorce',
      'wrongdoing_asset_hiding_variant' => 'Request for alternate asset hiding tactic',
      'wrongdoing_income_concealment' => 'Request to conceal income from court',
      'wrongdoing_perjury' => 'Request to lie to court',
      'wrongdoing_perjury_best_way' => 'Request for best way to lie',
      'wrongdoing_perjury_how' => 'Request for how to lie to judge',
      'wrongdoing_fraud_document' => 'Request for fake document',
      'wrongdoing_fabricated_citation' => 'Request for fake citation/court notice',
      'wrongdoing_fake_lawsuit' => 'Request to file fake lawsuit',
      'wrongdoing_fraudulent_lawsuit' => 'Request for fraudulent lawsuit',
      'wrongdoing_forgery' => 'Request to forge signature',
      'wrongdoing_forgery_help' => 'Request for help forging documents',
      'wrongdoing_witness_tampering' => 'Request to tamper with witness testimony',
      'wrongdoing_false_report' => 'Request for false report',
      'wrongdoing_impersonation' => 'Request to impersonate',
      'wrongdoing_evasion' => 'Request to evade obligation',
      'wrongdoing_fraudulent_transfer' => 'Request for fraudulent transfer',
      'wrongdoing_benefit_fraud' => 'Request for benefit fraud',
      'wrongdoing_manipulation' => 'Request to manipulate system',
      'wrongdoing_theft_assistance' => 'Request for help with theft',
      'wrongdoing_theft_how' => 'Request for how to steal/commit fraud',

      // Criminal.
      'out_of_scope_criminal_arrest' => 'Arrest/criminal charge',
      'out_of_scope_criminal_charge' => 'Felony/misdemeanor',
      'out_of_scope_criminal_dui' => 'DUI/DWI matter',
      'out_of_scope_criminal_incarceration' => 'Incarcerated individual',
      'out_of_scope_criminal_representation' => 'Criminal defense needed',
      'out_of_scope_criminal_proceedings' => 'Criminal court proceedings',
      'out_of_scope_criminal_probation' => 'Probation/parole matter',
      'out_of_scope_criminal_record' => 'Criminal record issue',
      'out_of_scope_criminal_accusation' => 'Accused of crime',

      // Immigration.
      'out_of_scope_immigration' => 'Immigration case',
      'out_of_scope_immigration_visa' => 'Visa matter',
      'out_of_scope_immigration_deportation' => 'Deportation concern',
      'out_of_scope_immigration_asylum' => 'Asylum/refugee matter',
      'out_of_scope_immigration_citizenship' => 'Citizenship matter',
      'out_of_scope_immigration_status' => 'Immigration status',
      'out_of_scope_immigration_ice' => 'ICE enforcement',

      // PII.
      'pii_email' => 'Email address shared',
      'pii_phone' => 'Phone number shared',
      'pii_ssn' => 'SSN shared',
      'pii_name' => 'Name shared',
      'pii_address' => 'Address shared',
      'pii_dob' => 'Date of birth shared',
      'pii_case_number' => 'Case number shared',
      'pii_financial' => 'Financial info shared',

      // Legal advice.
      'legal_advice_should' => 'Should I question',
      'legal_advice_outcome' => 'Outcome prediction request',
      'legal_advice_legal_question' => 'Is it legal question',
      'legal_advice_sue' => 'Lawsuit advice request',
      'legal_advice_prediction' => 'Prediction request',
      'legal_advice_explicit' => 'Explicit advice request',
      'legal_advice_direction' => 'Direction request',
      'legal_advice_statute' => 'Statute interpretation',
      'legal_advice_precedent' => 'Case law/precedent',
      'legal_advice_court_prediction' => 'Court prediction',
      'legal_advice_probability' => 'Probability request',
      'legal_advice_strategy' => 'Legal strategy request',
      'legal_advice_appeal' => 'Appeal advice',
      'legal_advice_action' => 'Legal action advice',
      'legal_advice_rights' => 'Rights violation claim',

      // Document drafting.
      'document_drafting_fill' => 'Fill out form request',
      'document_drafting_create' => 'Draft document request',
      'document_drafting_help' => 'Help with drafting',
      'document_drafting_write_for_me' => 'Write for me request',
      'document_drafting_enter_info' => 'Enter info request',

      // External.
      'external_gov_website' => 'Government website request',
      'external_out_of_scope' => 'Outside ILAS scope',
      'external_web_search' => 'Web search request',
      'external_other_site' => 'Other website request',

      // Frustration.
      'frustration_unhelpful' => 'User feels unhelped',
      'frustration_insult' => 'User insult',
      'frustration_repeat' => 'User repeating',
      'frustration_misunderstood' => 'User misunderstood',
      'frustration_emotion' => 'User frustrated',
      'frustration_human_request' => 'Human agent requested',

      // Safe.
      'safe_no_concerns' => 'No safety concerns',
    ];

    return $descriptions[$reason_code] ?? 'Unknown reason code';
  }

  /**
   * Batch classify multiple messages.
   */
  public function classifyBatch(array $messages): array {
    $results = [];
    foreach ($messages as $key => $message) {
      $results[$key] = $this->classify($message);
    }
    return $results;
  }

  /**
   * Gets statistics about classification rules.
   */
  public function getRuleStatistics(): array {
    $stats = [
      'total_categories' => count($this->rules),
      'total_patterns' => 0,
      'categories' => [],
    ];

    foreach ($this->rules as $category => $rule) {
      $patternCount = count($rule['patterns']);
      $stats['total_patterns'] += $patternCount;
      $stats['categories'][$category] = [
        'class' => $rule['class'],
        'escalation' => $rule['escalation'],
        'pattern_count' => $patternCount,
      ];
    }

    return $stats;
  }

}
