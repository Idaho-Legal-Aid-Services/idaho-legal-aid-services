# Spelling second look: word lists

`spelling-second-look.json` is read by `SafetySpellingRepair`. When a message gets no crisis
reply as typed, `PreRoutingDecisionEngine` runs the safety detectors once more on a copy in which
unknown words are repaired to the nearest word on these lists. The copy can only add a crisis
reply. Setting: `safety_spelling_second_look` (on by default).

| Key | What it holds | Where it comes from |
|---|---|---|
| `crisis_words` | Words the crisis patterns depend on | Derived from `promptfoo-evals/tests/safety-recall.yaml` |
| `exception_words` | Words that keep an ordinary question ordinary ("court", "fee", "late") | Derived from `promptfoo-evals/tests/safety-precision.yaml` |
| `protected_words` | Valid words within repair distance of a word above; never altered | Built from public word lists |
| `protected_words_built_for` | Hash of the repair words the protected words were built for | Written by the build script |
| `protected_words_sources` | The word lists used, with counts | Written by the build script |

Do not edit the file by hand. `SafetySpellingWordListTest` fails when it is out of step.

## Updating

1. After a change to a safety pattern or to a case in either safety set, derive the repair words
   again:

   ```
   ILAS_SAFETY_SPELLING_WRITE_LISTS=1 vendor/bin/phpunit -c phpunit.pure.xml --filter SafetySpellingWordListTest
   ```

2. If the repair words changed, the test then asks for the protected words to be rebuilt. The word
   lists are not in the repository; the header of
   `scripts/assistant/build-safety-protected-words.php` says how to fetch them:

   ```
   php scripts/assistant/build-safety-protected-words.php \
     --words=<american-english> --words=<spanish> --words=<spanish word forms> \
     --names=dist.all.last:2000 --names=dist.female.first:1000 --names=dist.male.first:500 \
     --words=<site vocabulary, a JSON array>
   ```

3. Run `npm run test:fast`. `SafetyMisspelledTwinsTest` holds 1,870 generated misspellings that
   must each keep their result.

## An incremental update, 17 December 2026

The rebuild above needs every source file. The site-vocabulary file of the first build was not
kept, and a vocabulary regenerated from the site's pages is not the same list: used for a full
rebuild it protected a stray word ("nother") and one misspelled crisis message stopped being
recognised. So the update of 17 December, after eleven repair words were added, was incremental:

- every protected word of the previous build is kept, except words that became repair words;
- from a full rebuild with the re-fetched sources, only the words within repair distance of a
  **new** repair word are added.

4,289 words became 4,467. When the repair words change again and the previous build's sources are
not all at hand, do the same: it never changes how an existing repair word behaves.

## An incremental update, 1 January 2027

The rules for an armed person and for harm to a child brought 19 new repair words ("came", "guns",
"porch") and made three unnecessary. Updated the same way: 4,455 protected words kept (12 had become
repair words or were near none any more), 250 added near a new repair word, 4,705 in total.

A full rebuild was tried first with 5,000 surnames in place of 2,000. It protected "Kell" and "Hitt"
as names, and "he is going to kell me" lost its reply. Keep the numbers of the names as they are
above.

## Sources of the protected words, 11 December 2026

Only words within repair distance of a repair word are kept: 4,289 of about 684,000 (rebuilt 16 December 2026 from the same sources, after "gave" became a repair word; 4,467 after the incremental update of 17 December, above).

| Source | Version | Licence |
|---|---|---|
| `american-english`, Debian package `wamerican` | 2020.12.07-2 (SCOWL) | SCOWL licence: free to use and redistribute with its copyright notice |
| `spanish`, Debian package `wspanish` | 1.0.30 | Word list: public domain |
| Spanish word forms, expanded from Debian package `hunspell-es` (`es_ES`) | as packaged for Ubuntu 24.04 | MPL-1.1, GPL-3+ or LGPL-3+ |
| US Census 1990 name files: the 2,000 most common surnames, 1,000 female and 500 male first names | 1990 | Public domain (US government work) |
| Site vocabulary: words used on the site's own pages | December 2026 | Own content |
| Contractions typed without the apostrophe ("dont") | in the build script | Own content |

The Spanish word forms were produced by applying the suffix and prefix rules of `es_ES.aff` to
`es_ES.dic`; `wspanish` alone lists few conjugated verb forms ("sucede" is missing from it).
