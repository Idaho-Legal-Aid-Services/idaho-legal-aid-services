<?php

/**
 * @file
 * Builds the protected-word list for the assistant's spelling second look.
 *
 * The second look (SafetySpellingRepair) repairs a token that is not a known
 * word to the nearest crisis or exception word. A valid word must never be
 * repaired: "bill" is not a misspelling of "kill". Shipping whole
 * dictionaries is not needed for that. A word that is not within repair
 * distance of any repair word is never altered anyway, so this script keeps
 * only the valid words that are within repair distance of one, and writes
 * them to config/safety/spelling-second-look.json.
 *
 * The result is only valid for the repair words it was built for. Their hash
 * is stored next to the list, and SafetySpellingWordListTest fails when the
 * repair words change without this script being run again.
 *
 * The word lists are not in the repository. On a Debian or Ubuntu machine:
 *   apt-get download wamerican wspanish && for d in *.deb; do dpkg-deb -x "$d" x; done
 *   curl -O https://www2.census.gov/topics/genealogy/1990surnames/dist.all.last
 *   curl -O https://www2.census.gov/topics/genealogy/1990surnames/dist.female.first
 *   curl -O https://www2.census.gov/topics/genealogy/1990surnames/dist.male.first
 *
 * Usage, from the repository root:
 *   php scripts/assistant/build-safety-protected-words.php \
 *     --words=x/usr/share/dict/american-english --words=x/usr/share/dict/spanish \
 *     --names=dist.all.last:5000 --names=dist.female.first:1500 --names=dist.male.first:1000 \
 *     [--words=<more one-word-per-line or JSON-array files>] [--lists=<file>] [--dry-run]
 *
 *   --words=<file>     A list of valid words: one per line, or a JSON array.
 *   --names=<file>:<n> A US Census name file; the n most frequent names.
 *   --lists=<file>     The word-list file to update. Default: the module's.
 *   --dry-run          Print the counts and write nothing.
 */

use Drupal\ilas_site_assistant\Service\InputNormalizer;
use Drupal\ilas_site_assistant\Service\SafetySpellingRepair;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$words_files = [];
$name_files = [];
$lists_file = $root . '/web/modules/custom/ilas_site_assistant/config/safety/spelling-second-look.json';
$dry_run = FALSE;
foreach (array_slice($argv, 1) as $argument) {
  if (str_starts_with($argument, '--words=')) {
    $words_files[] = substr($argument, 8);
  }
  elseif (str_starts_with($argument, '--names=')) {
    [$file, $count] = array_pad(explode(':', substr($argument, 8), 2), 2, '0');
    $name_files[] = [$file, (int) $count];
  }
  elseif (str_starts_with($argument, '--lists=')) {
    $lists_file = substr($argument, 8);
  }
  elseif ($argument === '--dry-run') {
    $dry_run = TRUE;
  }
  else {
    fwrite(STDERR, "Unknown argument: $argument\n");
    exit(2);
  }
}
if ($words_files === [] && $name_files === []) {
  fwrite(STDERR, "Give at least one --words or --names file. See the top of this file.\n");
  exit(2);
}

$lists = json_decode((string) file_get_contents($lists_file), TRUE);
if (!is_array($lists) || empty($lists['crisis_words'])) {
  fwrite(STDERR, "No crisis_words in $lists_file. Derive them first: ILAS_SAFETY_SPELLING_WRITE_LISTS=1 vendor/bin/phpunit -c phpunit.pure.xml --filter SafetySpellingWordListTest\n");
  exit(1);
}
$repair = array_fill_keys(array_merge($lists['crisis_words'], $lists['exception_words'] ?? []), TRUE);

// Repair words by length, so that only words of a reachable length are
// compared.
$by_length = [];
foreach (array_keys($repair) as $word) {
  $by_length[strlen((string) $word)][] = (string) $word;
}

/**
 * The tokens of a source entry as the second look would see them.
 */
function ilas_safety_tokens(string $entry): array {
  $folded = mb_strtolower(InputNormalizer::foldForMatching($entry));
  preg_match_all('/[^\W_]+/u', $folded, $matches);
  return array_filter($matches[0], static fn(string $token): bool => strlen($token) >= SafetySpellingRepair::MIN_WORD_LENGTH && ctype_lower($token));
}

// Contractions typed without the apostrophe. No dictionary lists them, the
// safety patterns accept them ("dont want to live"), and repairing "dont" to
// the exception word "don" would break that match.
$contractions = [
  'dont', 'cant', 'wont', 'didnt', 'doesnt', 'isnt', 'wasnt', 'arent', 'werent', 'havent', 'hasnt', 'hadnt',
  'couldnt', 'wouldnt', 'shouldnt', 'aint', 'ive', 'youre', 'youve', 'theyre', 'theyve', 'thats', 'whats', 'theres',
  'heres', 'lets', 'hes', 'shes', 'weve', 'whos', 'itll', 'youll', 'theyll',
];

$candidates = array_fill_keys($contractions, TRUE);
$sources = [sprintf('contractions without apostrophe (%d, in this script)', count($contractions))];
foreach ($words_files as $file) {
  $raw = (string) file_get_contents($file);
  $entries = str_starts_with(ltrim($raw), '[') ? (array) json_decode($raw, TRUE) : preg_split('/\R/', $raw);
  $before = count($candidates);
  foreach ($entries as $entry) {
    foreach (ilas_safety_tokens((string) $entry) as $token) {
      $candidates[$token] = TRUE;
    }
  }
  $sources[] = sprintf('%s (%d entries, %d new tokens)', basename($file), count($entries), count($candidates) - $before);
}
foreach ($name_files as [$file, $count]) {
  $before = count($candidates);
  $taken = 0;
  foreach (preg_split('/\R/', (string) file_get_contents($file)) as $line) {
    if ($count > 0 && $taken >= $count) {
      break;
    }
    $name = strtok(trim($line), " \t");
    if ($name === FALSE || $name === '') {
      continue;
    }
    $taken++;
    foreach (ilas_safety_tokens($name) as $token) {
      $candidates[$token] = TRUE;
    }
  }
  $sources[] = sprintf('%s (first %d names, %d new tokens)', basename($file), $taken, count($candidates) - $before);
}

$protected = [];
foreach (array_keys($candidates) as $candidate) {
  $candidate = (string) $candidate;
  if (isset($repair[$candidate])) {
    continue;
  }
  $length = strlen($candidate);
  $limit = SafetySpellingRepair::allowedEdits($length);
  for ($other = $length - $limit; $other <= $length + $limit; $other++) {
    foreach ($by_length[$other] ?? [] as $word) {
      // A swap costs two in levenshtein() and one here, so twice the limit
      // is a safe, fast first filter.
      if (levenshtein($candidate, $word) <= 2 * $limit && SafetySpellingRepair::distance($candidate, $word, $limit) <= $limit) {
        $protected[] = $candidate;
        continue 3;
      }
    }
  }
}
sort($protected, SORT_STRING);

printf("%d candidate tokens, %d repair words, %d protected words\n", count($candidates), count($repair), count($protected));
foreach ($sources as $source) {
  echo "  $source\n";
}
if ($dry_run) {
  exit(0);
}

$lists['protected_words'] = $protected;
$lists['protected_words_built_for'] = SafetySpellingRepair::hashOfWords(array_map('strval', array_keys($repair)));
$lists['protected_words_sources'] = $sources;
file_put_contents($lists_file, json_encode($lists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
echo "Wrote $lists_file\n";
