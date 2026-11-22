=== Foliosift – PDF Accessibility Scanner ===
Contributors: softglaze
Tags: accessibility, pdf, wcag, media library, documents
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

PDF accessibility scanner for the Media Library: finds untagged, scanned and untitled PDFs so you can sort them into fix, probably exempt or archive.

== Description ==

Foliosift is a PDF accessibility scanner for the WordPress Media Library: it lists the PDFs on your site and checks, on your own server, whether each one is tagged, scanned, titled and has a language set. Staff can then sort every file into fix, probably exempt or archive and export the list as CSV to plan remediation work ahead of the deadlines in Title II of the Americans with Disabilities Act (ADA).
Foliosift does not fix files and does not make any document compliant. It is for staff of state and local governments, schools, universities and libraries, and the agencies that run their websites. It works through the whole PDF collection, records where each file is used and checks each file against the conditions of the rule's two exceptions, on your own server and across a multisite network, with no remediation service attached.

= What it does =

* Lists the PDFs in the Media Library, and PDFs linked from posts, pages, menus, block widgets and templates.
* Reads each file on your server: structure tags, title, document language, whether there is a text layer or only scanned images, page count, form fields, encryption and dates.
* Shows where each PDF is used, and whether that page is published.
* Quotes the two exceptions in the U.S. Department of Justice rule, asks your staff the questions the plugin cannot answer, and suggests fix, probably exempt or archive candidate. Your staff record the decision.
* Tracks a decision, a status (for example "With a vendor" or "Checked by staff") and dated notes for each file.
* Exports a filtered CSV for remediation vendors.
* On multisite, shows a network report with totals for every site.
* Includes WP-CLI commands for large libraries: `wp softglaze-pdft scan`, `status`, `export` and `network-report`.

= What it does not do =

* It does not fix, tag, OCR or convert PDFs.
* It does not make any document or website compliant with any law or standard.
* It does not move, rename, replace or delete files.
* It does not send files or data anywhere.
* It does not add anything to your public site.

= How the triage works =

Choose the rule profile your organisation has decided applies to it: U.S. ADA Title II for a public entity with a total population of 50,000 or more (rule date April 26, 2027), under 50,000 or a special district government (April 26, 2028), or a date you enter. For each PDF the plugin checks the conditions of two separate exceptions in 28 CFR 35.201. In short (a summary for information, not the rule text and not legal advice; the plugin screens quote the rule in full, and the current text is in the eCFR at https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.201):

* Archived web content (35.201(a), defined in 35.104): created before the compliance date, retained exclusively for reference, research, or recordkeeping, not altered after archiving, and stored in a dedicated area clearly identified as archived.
* Preexisting conventional electronic documents (35.201(b)): available before the compliance date, "unless such documents are currently used to apply for, gain access to, or participate in" your services, programs, or activities.

Conditions the site can answer are filled in; the others are questions for your staff. The plugin then shows which conditions are met, not met or unknown, and a suggestion with its reasons. Your staff record every decision; the plugin never records one for them.

= Not legal advice =

This plugin helps you find, prioritise and document PDFs for remediation. It is not legal advice, and it does not make any document compliant. Your organisation decides whether an exception applies. Read the rule in the eCFR (https://www.ecfr.gov/current/title-28/chapter-I/part-35/subpart-H) and the Department of Justice fact sheet at https://www.ada.gov/resources/2024-03-08-web-rule/, and check them for changes.

= Privacy =

Everything is stored in your WordPress database: facts read from your PDFs, where they are used, and your staff's answers, decisions and notes. Nothing about visitors is collected, and nothing is sent anywhere.

Foliosift is made by SoftGlaze. Please report problems in this plugin's support forum.

== Third-party library ==

This plugin bundles smalot/pdfparser 2.13.1 (https://github.com/smalot/pdfparser), licensed under the GNU Lesser General Public License v3.0 (LGPL-3.0), to read PDF structure on your server. It also bundles symfony/polyfill-mbstring 1.43.3 (MIT) and the Composer autoloader files that load them (MIT). All of them are copied into the vendor-prefixed folder with their namespaces prefixed to `SoftGlaze\PdfTriage\Vendor\` by Strauss, so they cannot clash with other plugins; the modified files carry a notice saying so. Their licence texts, and the GPL v3 text that the LGPL refers to, are included in the plugin. composer.json and composer.lock are included.

== External services ==

This plugin does not connect to any external service. It never downloads PDFs from other websites, and all analysis runs on your own server.

The admin screens show links that you may choose to open, but the plugin never requests them: ecfr.gov and ada.gov (the rule text and the Department of Justice fact sheet) and w3.org (WCAG 2.1 and its PDF techniques). The About tab also names the bundled libraries' sources on github.com, as plain text.

== Installation ==

1. Install and activate the plugin, or network-activate it on multisite.
2. Go to Media > PDF Accessibility and press Start scan. Scanning runs in the background in small batches; keep the screen open to speed it up, or run `wp softglaze-pdft scan`.
3. In Settings, choose the rule profile your organisation applies, and list the address of your archive area if you have one.

PDF analysis needs the PHP zlib and iconv extensions, which most hosts enable. Without them, the inventory, triage and export still work.

== Frequently Asked Questions ==

= Will this make our PDFs meet the ADA Title II rule? =

No. It shows which PDFs need work, which may fall under an exception, and records your decisions. Fixing a PDF needs a PDF editor or a remediation service.

= Does it send our files anywhere? =

No. Files are read on your own server and nothing leaves the site.

= Which PDFs does it find? =

PDF attachments in the Media Library, and links to PDFs in posts, pages, reusable blocks, templates, navigation menus and block widgets. Custom fields can be included in Settings. Files on other websites are listed but never downloaded. Same-site files outside the uploads folder are listed but not analysed.

= What does "Structure tags present" mean? =

The file has a tag structure (StructTreeRoot) that screen readers use for headings, lists and reading order. It shows that tags exist, not that they are correct; a manual check is still needed.

= What does "probably exempt" mean? =

That the conditions of one exception appear to be met, based on the site's data and your staff's answers. It is information for your decision, not a legal determination.

= Our site was migrated and the upload dates are wrong. =

On the file's page, enter the date it was first posted (question Q4). The plugin uses your date in place of the upload date and records who changed it.

= Some files say "Larger than the analysis limit" or "Needs more memory". =

Files over "Largest file to read in full" (Settings, 20 MB by default) are listed with the facts from their first and last bytes. Before a parse, Foliosift estimates the memory it needs: the larger of the file size times the memory factor (8) and 5 KB per PDF object, plus 32 MB, plus 1 KB per stacked comment. A file whose estimate does not fit under the PHP memory limit waits as "Needs more memory". During the parse, the data all compressed streams of one file expand to may use half of the memory left after the 32 MB, the stacked comments and two copies of the file (at least 32 MB); objects found in object streams beyond the estimate's count take 5 KB each of that share. A file that needs more also waits as "Needs more memory". Raise the limit in Settings, or run `wp softglaze-pdft scan --max-mb=100 --max-memory=1024` on the server.

= Does it move, rename or delete files? =

No. "Archive candidate" is a label. Moving a file to an archive area, replacing it or deleting it is your staff's action.

= What happens when I delete the plugin? =

By default your scan results, decisions and notes are kept. Turn on "Delete all Foliosift data from this site when the plugin is deleted" in Settings to remove them. Your PDFs are never touched.

= Does it work on multisite? =

Yes. Each site has its own inventory. When the plugin is network-activated, Network Admin > Sites > PDF Accessibility report shows totals for every site.

= Are there hooks for developers? =

Actions: `softglaze_pdft_document_analysed` ($document_id, $signals), `softglaze_pdft_decision_changed` ($document_id, $from, $to) and `softglaze_pdft_scan_finished` ($run_id, $counts). Filters:

* `softglaze_pdft_capability`: the capability for Foliosift's screens (default manage_options).
* `softglaze_pdft_max_parse_bytes`: the largest file read in full.
* `softglaze_pdft_memory_factor` ($factor, $file_size): the factor of the size term in the estimate above.
* `softglaze_pdft_batch_time_budget` ($seconds, $driver): seconds one batch may work.
* `softglaze_pdft_scan_post_types`: post types searched for PDF links.
* `softglaze_pdft_export_columns`: the CSV columns.
* `softglaze_pdft_document_actions` ($actions, $row): extra links on a file's page.
* `softglaze_pdft_admin_tabs`: extra tabs after About.

== Screenshots ==

1. Overview: PDF counts, signal summary, scan progress and the highest-priority files.
2. Documents list filtered to untagged PDFs used on published pages.
3. A document's signals, with what each one means and where the file is used.
4. Exception checklists with the staff questions and the suggestion.
5. Export screen with the CSV column choices.
6. Network report with totals for each site.

== Changelog ==

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
