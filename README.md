# Foliosift – PDF Accessibility Scanner

A WordPress plugin that lists the PDFs on a site, reads accessibility signals from each file on the site's own server, and helps staff sort every file into fix, probably exempt or archive candidate, with a status, dated notes and a CSV export.

Foliosift helps you find, prioritise and document PDFs for remediation. It is not legal advice, and it does not make any document or website compliant with any law or standard.

- Version 1.0.0
- WordPress 6.5 or later, PHP 7.4 or later
- Licence: GPLv2 or later
- Made by [SoftGlaze](https://softglaze.com)

It is written for staff of state and local governments, schools, universities and libraries, and the agencies that run their websites, who work through a collection of PDFs under the web accessibility rule in Title II of the Americans with Disabilities Act (ADA).

## What it does

- Lists the PDFs in the Media Library, and PDFs linked from posts, pages, menus, block widgets and templates.
- Reads each file on your server: structure tags, title, document language, whether there is a text layer or only scanned images, page count, form fields, encryption and dates.
- Shows where each PDF is used, and whether that page is published.
- Quotes the two exceptions in the U.S. Department of Justice rule (28 CFR 35.201), asks your staff the questions the plugin cannot answer, and suggests fix, probably exempt or archive candidate. Your staff record the decision.
- Tracks a decision, a status (for example "With a vendor" or "Checked by staff") and dated notes for each file.
- Exports a filtered CSV for remediation vendors.
- On multisite, shows a network report with totals for every site.
- Includes WP-CLI commands for large libraries: `wp softglaze-pdft scan`, `status`, `export` and `network-report`.

## What it does not do

- It does not fix, tag, OCR or convert PDFs.
- It does not make any document or website compliant with any law or standard.
- It does not move, rename, replace or delete files.
- It does not send files or data anywhere.
- It does not add anything to your public site.

A signal such as "Structure tags present" shows that tags exist, not that they are correct. A PDF can show every signal and still have problems that only a manual check finds, such as reading order, alternative text, table structure and colour contrast.

## Screenshots

**1. Overview: PDF counts, signal summary, scan progress and the highest-priority files.**

![Overview: PDF counts, signal summary, scan progress and the highest-priority files](.github/screenshots/screenshot-1.png)

**2. Documents list filtered to untagged PDFs used on published pages.**

![Documents list filtered to untagged PDFs used on published pages](.github/screenshots/screenshot-2.png)

**3. A document's signals, with what each one means and where the file is used.**

![A document's signals, with what each one means and where the file is used](.github/screenshots/screenshot-3.png)

**4. Exception checklists with the staff questions and the suggestion.**

![Exception checklists with the staff questions and the suggestion](.github/screenshots/screenshot-4.png)

**5. Export screen with the CSV column choices.**

![Export screen with the CSV column choices](.github/screenshots/screenshot-5.png)

**6. Network report with totals for each site.**

![Network report with totals for each site](.github/screenshots/screenshot-6.png)

## Requirements

- WordPress 6.5 or later (tested up to 7.1), single site or multisite.
- PHP 7.4 or later.
- The PHP zlib and iconv extensions for PDF analysis. Most hosts enable both. Without them, the inventory, triage and export still work.

## Installation

Install the plugin from its ZIP file, `foliosift-pdf-accessibility-scanner.zip`, attached to a release of this repository or built with `tools/build-zip.ps1` (see [Building the plugin ZIP](#building-the-plugin-zip)). The archive that GitHub offers under "Code > Download ZIP" is the development repository, not an installable plugin.

1. In WordPress, go to Plugins > Add New Plugin > Upload Plugin, choose the ZIP and activate it (on multisite, network-activate it).
2. Go to Media > PDF Accessibility and press Start scan. Scanning runs in the background in small batches; keep the screen open to speed it up, or run `wp softglaze-pdft scan`.
3. In Settings, choose the rule profile your organisation applies, and list the address of your archive area if you have one.

## Development

The plugin is plain PHP with one JavaScript file and one CSS file; there is no JavaScript build. The development tools run PHP as WebAssembly ([php-wasm](https://www.npmjs.com/package/@php-wasm/node)) through Node.js, and the tests use SQLite, so neither a local PHP nor a database server is needed.

The tools were written and tested on Windows 11 with Git for Windows (Git Bash). The shell scripts are POSIX `sh`; the ZIP build is a Windows PowerShell 5.1 script. The fixture generator draws its Arabic sample text with a font from `C:\Windows\Fonts`; on other systems it skips that one file.

### Layout

| Path | What it holds |
|---|---|
| `foliosift-pdf-accessibility-scanner/` | The plugin. Everything that ships is here; `vendor-prefixed/` is built, not committed. |
| `tests/` | The PHPUnit suite (WordPress test library, PHPUnit 9.6). `tests/data/reference-text.md` holds the quoted rule text and interface strings the tests compare with. |
| `phpunit.xml`, `phpcs.xml.dist` | PHPUnit and PHP_CodeSniffer configuration. |
| `tools/setup-dev.sh` | Downloads and prepares everything below. |
| `tools/run-tests-wasm.sh` | Runs the suite in php-wasm against SQLite. |
| `tools/build-zip.ps1` | Builds and audits the plugin ZIP. |
| `tools/audit-vendor-prefixed.php`, `tools/add-strauss-notices.php` | Build steps: the audit of the prefixed library and its modification notices. |
| `tools/measure.php` | Measures the analyser on PDF files; the crash-recovery tests run it in a child process. |
| `tools/composer.json`, `tools/composer.lock` | Development packages: PHPUnit, PHP_CodeSniffer, WordPress Coding Standards, PHPCompatibilityWP. |
| `tools/bin/CHECKSUMS.txt` | Versions and SHA-256 sums of Composer and Strauss. |
| `tools/fixtures/` | Python generators and checkers of the test PDFs, and their `requirements.txt`. |
| `dev/phpwasm/` | The php-wasm runner (`php.mjs`) and its npm packages. |
| `dev/wp-tests-config.php` | Configuration for the WordPress test library. |

### Setup

You need Git, curl, Node.js 24.18 or later with npm, and Python 3.10 or later.

```sh
sh tools/setup-dev.sh
```

The script downloads each item from its own source at a pinned version and checks it against a checksum:

- `@php-wasm/node` 3.1.65 and its dependencies from npm (`npm ci` in `dev/phpwasm/`);
- WordPress 7.1.5 and 6.5.7 from wordpress.org, with the SQLite Database Integration 3.1.3 plugin from WordPress.org as the database drop-in, into `dev/phpwasm/wp/`;
- the WordPress PHPUnit test library at wordpress-develop tag 7.1.3, a sparse clone into `dev/wpdev-src/`;
- Composer 2.10.3 from getcomposer.org and Strauss 0.31.1 from its GitHub release, into `tools/bin/`;
- the development packages from `tools/composer.lock` into `tools/vendor/`;
- the bundled library into the plugin folder (`composer install --no-dev`, then Strauss), because the tests load the plugin from source;
- the Python packages in `tools/fixtures/requirements.txt` into `tools/.venv/`, then the test PDFs into `dev/fixtures/`, checked by `tools/fixtures/verify-fixtures.py`.

Run it again at any time: finished steps are skipped, and `--force` redoes them. Composer downloads its packages from GitHub; if GitHub's limit for anonymous downloads stops it, wait an hour or give Composer a token through the `COMPOSER_AUTH` environment variable.

### Running the tests

```sh
sh tools/run-tests-wasm.sh --php 8.3
```

Other cells of the matrix:

```sh
sh tools/run-tests-wasm.sh --php 7.4 --wp 6.5.7    # the floor: PHP 7.4 and WordPress 6.5
sh tools/run-tests-wasm.sh --php 8.4
sh tools/run-tests-wasm.sh --php 8.3 --multisite
sh tools/run-tests-wasm.sh --php 8.3 --filter QuickScanTest --testdox
```

Each run deletes and reinstalls the SQLite test database in `dev/phpwasm/data/`. The tests run on SQLite through the SQLite Database Integration drop-in, not on MySQL. The tests that need a symbolic link are skipped where the platform cannot create one (php-wasm on a Windows folder cannot).

### Coding standards

```sh
MSYS_NO_PATHCONV=1 node dev/phpwasm/php.mjs /work/tools/vendor/bin/phpcs --standard=/work/phpcs.xml.dist
```

php-wasm mounts the repository at `/work`; `MSYS_NO_PATHCONV=1` stops Git Bash from rewriting those paths. The ruleset is WordPress, WordPress-Docs and PHPCompatibilityWP for PHP 7.4 and later.

### Building the plugin ZIP

```sh
powershell -NoProfile -ExecutionPolicy Bypass -File tools/build-zip.ps1
```

The script copies the plugin's committed files (minus `.distignore`) to `build/`, runs `composer install --no-dev` and Strauss in php-wasm, adds the modification notices, removes `vendor/` and the library's development files, audits the tree (prefixed namespaces only, no development files, archives or dotfiles, licence files present, no byte-order marks, a direct-access guard in every PHP file), and writes `dist/foliosift-pdf-accessibility-scanner.zip`.

### Continuous integration

[![CI](https://github.com/softglazee/foliosift-pdf-accessibility-scanner/actions/workflows/ci.yml/badge.svg)](https://github.com/softglazee/foliosift-pdf-accessibility-scanner/actions/workflows/ci.yml)

GitHub Actions runs `.github/workflows/ci.yml` on every push to `main`, on every pull request and on demand. The PHP jobs run on Windows with the commands above, in Git Bash and Windows PowerShell:

- PHP_CodeSniffer with `phpcs.xml.dist`;
- the PHPUnit suite on PHP 7.4, 8.3 and 8.4 with WordPress 7.1.5, on PHP 8.3 with WordPress 7.1.5 as multisite, and on PHP 7.4 with WordPress 6.5.7;
- the ZIP build and its audit, keeping the ZIP as a workflow artifact;
- [Plugin Check](https://wordpress.org/plugins/plugin-check/), through the [plugin-check-action](https://github.com/WordPress/plugin-check-action), on that ZIP in a WordPress environment on Linux: once with the `plugin_repo` category (the prefixing check excluded, as the WordPress.org upload form does), and once with every default check. Any error or warning fails the job.

The actions are pinned to commit SHAs, and Dependabot proposes their updates once a week.

## Privacy and external services

Foliosift does not connect to any external service. Every PDF is read on the site's own server; PDFs on other websites are listed but never downloaded. Scan results, usage, and your staff's answers, decisions and notes are stored in the site's WordPress database. Nothing about visitors is collected, and nothing is sent anywhere. There is no tracking or analytics of any kind.

The admin screens show links that staff may choose to open, but the plugin never requests them: ecfr.gov and ada.gov (the rule text and the Department of Justice fact sheet) and w3.org (WCAG 2.1 and its PDF techniques).

## Bundled library

The plugin bundles [smalot/pdfparser](https://github.com/smalot/pdfparser) 2.13.1, licensed under the GNU Lesser General Public License v3.0 (LGPL-3.0), to read PDF structure. It also bundles symfony/polyfill-mbstring 1.43.3 (MIT) and the Composer autoloader files that load them (MIT). [Strauss](https://github.com/BrianHenryIE/strauss) 0.31.1 copies them into `vendor-prefixed/` with their namespaces prefixed to `SoftGlaze\PdfTriage\Vendor\`, so they cannot clash with other plugins, and the modified files carry a notice saying so. The licence texts, and the GPL v3 text that the LGPL refers to, are in the plugin's `licenses/` folder and beside each library; `licenses/third-party-notices.txt` lists each one.

## Reporting security issues

Please report security problems privately, as described in [SECURITY.md](SECURITY.md), not in public issues.

## Licence

GPLv2 or later. See [LICENSE](LICENSE).

## Not legal advice

Foliosift helps you find, prioritise and document PDFs for remediation. It is not legal advice, and it does not make any document or website compliant with any law or standard. Suggestions are based on the rule text quoted on the plugin's screens and on the answers your staff give. Your organisation decides whether an exception applies. Check the current rule in the [eCFR](https://www.ecfr.gov/current/title-28/chapter-I/part-35/subpart-H) and the Department of Justice [fact sheet on ADA.gov](https://www.ada.gov/resources/2024-03-08-web-rule/).
