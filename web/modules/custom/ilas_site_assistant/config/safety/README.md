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

## Sources of the protected words, 11 December 2026

Only words within repair distance of a repair word are kept: 4,289 of about 684,000 (rebuilt 16 December 2026 from the same sources, after "gave" became a repair word).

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
