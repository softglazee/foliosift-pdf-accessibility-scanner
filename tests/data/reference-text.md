# Reference text for the tests

ProfilesTest, WordingTest and WorkflowTest compare the plugin's strings and screens with
this text, byte for byte. The quotes are 28 CFR part 35 as published in the eCFR (title 28
current to 2026-10-22), checked word for word on 2026-10-25. Quoted for information. Not
legal advice.

### §2.1 Compliance dates, 28 CFR 35.200(b) (as amended by the interim final rule, 91 FR 20902, 20 April 2026)
> (1) Beginning April 26, 2027, a public entity, other than a special district government, with a total population of 50,000 or more shall ensure that the web content and mobile apps that the public entity provides or makes available, directly or through contractual, licensing, or other arrangements, comply with Level A and Level AA success criteria and conformance requirements specified in WCAG 2.1, unless …
>
> (2) Beginning April 26, 2028, a public entity with a total population of less than 50,000 or any public entity that is a special district government shall ensure that …

Source: eCFR, https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.200 (amended by AG Order No. 6742-2026, 91 FR 20912, Apr. 20, 2026). Plain-language summary: https://www.ada.gov/resources/2024-03-08-web-rule/

### §2.2 Exception 1: archived web content, 28 CFR 35.201(a) and the definition in 28 CFR 35.104
> **§ 35.201** The requirements of § 35.200 do not apply to the following:
> **(a) Archived web content.** Archived web content as defined in § 35.104.

> **§ 35.104** *Archived web content* means web content that—
> (1) Was created before the date the public entity is required to comply with subpart H of this part, reproduces paper documents created before the date the public entity is required to comply with subpart H, or reproduces the contents of other physical media created before the date the public entity is required to comply with subpart H;
> (2) Is retained exclusively for reference, research, or recordkeeping;
> (3) Is not altered or updated after the date of archiving; and
> (4) Is organized and stored in a dedicated area or areas clearly identified as being archived.

Sources: eCFR, https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.201 and https://www.ecfr.gov/current/title-28/chapter-I/part-35/section-35.104

### §2.3 Exception 2: preexisting conventional electronic documents, 28 CFR 35.201(b)
> **(b) Preexisting conventional electronic documents.** Conventional electronic documents that are available as part of a public entity's web content or mobile apps before the date the public entity is required to comply with this subpart, unless such documents are currently used to apply for, gain access to, or participate in the public entity's services, programs, or activities.

> **§ 35.104** *Conventional electronic documents* means web content or content in mobile apps that is in the following electronic file formats: portable document formats (“PDF”), word processor file formats, presentation file formats, and spreadsheet file formats.

### §2.4 End of the quoted rule text

### §2.5 Exact UI strings for the legal framing (use verbatim; translatable)

**Footer on every Foliosift screen and above every CSV export button:**
> Foliosift helps you find, prioritise and document PDFs for remediation. It is not legal advice, and it does not make any document or website compliant with any law or standard. Suggestions are based on the rule text quoted on these screens and on the answers your staff give. Your organisation decides whether an exception applies. Check the current rule in the eCFR and at ADA.gov.

**Label above every block of quoted rule text and every exception checklist:**
> Quoted for information. Not legal advice.

**Under every signal summary:**
> Signals are automated reads of the file's structure. A PDF can show every signal and still have problems that only a manual check finds, such as reading order, alternative text, table structure and colour contrast.

**On the Settings rule-profile field:**
> The dates and exceptions below are quoted from the Electronic Code of Federal Regulations (eCFR) as retrieved on 25 October 2026. Rules can change. Choose the profile that your organisation has decided applies to it.

## Staff questions

- **Q1-US (in use):** "Is this document currently used to apply for, gain access to, or participate in any of your services, programs, or activities? For example: an application form, a permit request, a registration form, or instructions someone needs in order to use a service."
- **Q1-EU (in use):** "Is this document needed for active administrative processes relating to the tasks your organisation performs?"
- **Q2 (reference only):** "Is this document kept only for reference, research, or recordkeeping?"
- **Q3 (unaltered):** "Has this document stayed unchanged since it was archived (or since it was first posted, if it has not been archived yet)?"
- **Q4 (posted date):** "When was this document first posted on your website?" Date field. Defaults to the upload date; overriding it records `posted_override` and the user in the log. (Migrated sites often show the import date as the upload date.)
- **Q5 (paper original):** "Is this a copy of a paper document, or of other physical media, created before {cut-off date}?" Asked only when the posted date is on or after the cut-off.

## Bulk decision

The confirmation reads: "You are recording your organisation's decision for {n} files. The plugin does not make this decision, and its suggestions are not legal advice. Continue?".
