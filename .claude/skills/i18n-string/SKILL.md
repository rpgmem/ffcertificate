---
name: i18n-string
description: Add, change or remove a translatable string in this plugin — the English source call, the .pot and pt_BR .po entries, the compiled catalogues and the two translation guards. Use whenever a diff touches __(), _e(), esc_html__(), _x(), _n() or a script's localized strings.
---

# Changing a translatable string

The rules behind this are in `CLAUDE.md` (the language rule, and the catalogue-agreement and source-coverage guards in `CLAUDE.md` "The guards").

## 1. The source string

- English, in the source call, with the text domain `ffcertificate`. A string the code cannot read as a literal (built at run time) is not extracted; keep every user-facing string a literal.
- An apostrophe inside a single-quoted PHP literal is escaped: `'Point your phone\'s camera'`. Run `php -l` on the file after editing, because a wrong escape breaks the file, not the catalogue.
- Use `_x()` with a context when the same English word needs two translations, and `_n()` for a count.
- Add a `/* translators: */` comment above a call with placeholders, naming what each one is.

## 2. The catalogues

Edit both `languages/ffcertificate.pot` and `languages/ffcertificate-pt_BR.po`, keeping the entry shape:

```
#: includes/path/to/class-ffc-file.php
msgid "English source"
msgstr "Tradução"
```

- In the `.pot` the `msgstr` stays `""`. In the `.po` it is the pt_BR text: an empty `msgstr` fails the guard, because pt_BR would render the English.
- A changed source string changes the `msgid` in both files; the old entry goes, or the guard's direction B reports it as having no call site.
- Context: a `msgctxt "…"` line above the `msgid`. Plurals: `msgid_plural`, then `msgstr[0]` and `msgstr[1]`.
- Then recompile; never hand-edit the compiled files: `php .github/scripts/ffc-compile-translations.php`. It writes the `.mo` and the `.l10n.php` from the `.po`.

## 3. pt_BR wording

- Write natural Brazilian Portuguese for an operator in a public school network, not a word-for-word copy of the English.
- Fixed terms: *terminal* (the check-in tablet), *aplicativo* (the installed app), *celular* (a person's phone), *aparelho de presença* (a phone enrolled for presence), *Registro* for "Record" (never *ficha*), *Configurações* for "Settings".
- A path a reader is sent to ("Settings → Tab") names the tab exactly as translated.

## 4. Prove it

```
vendor/bin/phpunit --filter 'TranslationSourceCoverage|TranslationCatalogueAgreement|CommentLanguage'
```

`SettingsPathReferenceTest` also runs when the string names a Settings path.
