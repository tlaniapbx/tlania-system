# Copyright

Not legal advice. This file records copyright holders per component; the per-file notices and `NOTICE` are authoritative. Policy: `tlania-distro/docs/legal/COPYRIGHT-POLICY.md`.

## Original holders (preserved, never replaced)

- PaloSanto Solutions S.A. (Elastix), 2006 onwards: "Copyright (c) 2006 Palosanto Solutions S. A." in inherited file headers.
- Issabel Foundation and contributors, 2017 onwards: per-file lines such as "Copyright (c) 2017 Issabel Foundation".
- Individual authors named in file headers keep their notices verbatim.

## Tlania modifications

- Evert Daniel Romero Garrido <tlaniapbx@gmail.com> holds copyright in the Tlania modifications and in files first written by Tlania, stated per file as "2026 Evert Daniel Romero Garrido". This never replaces an original holder.
- Where git history shows a file was written only by the Tlania author and carries no license notice (`62` files), the copyright line is recorded in `REUSE.toml` and the license is `LicenseRef-Tlania-Unresolved`.
- Files with inherited or mixed authorship and no notice (`293` files, mostly `.hlp`, `.tpl`, `.sql`, scripts, images) are recorded with `NOASSERTION` as holder.

## Where the information lives

| Source | Files |
|---|---|
| SPDX tags in the file header | 61 |
| `REUSE.toml`, inherited Elastix/Issabel header text ("General Public License (GPL) Version 2", `GPL-2.0-only`) | 307 |
| `REUSE.toml`, other groups (vendored, unresolved) | see `REUSE.toml` |

## Third-party components

- Flot with time plugin (IOLA and Ole Laursen, 2007-2014), MIT.
- Raphael 2.1.4 (Dmitry Baranovskiy and Sencha Labs, 2008-2012), MIT.
- JustGage 1.1.0 (Bojan Djuricic, 2012-2015), MIT.
- jQuery Filestyle 1.5.1 (Markus Vinicius da Silva Lima, 2015), MIT.
- Facebox 1.2 (Chris Wanstrath, 2007-2008), MIT.
- `jquery2.javascript.js` embeds Stefan Petre plugin code (2006) dual licensed "MIT ... and GPL" with no GPL version stated; the file is NOASSERTION.

Details, versions and licenses: `THIRD_PARTY.md`.

## Media

Module icons and help screenshots (inherited Issabel/Elastix art) have no license statement: NOASSERTION. See `tlania-distro/docs/legal/MEDIA-LICENSE-COMPLIANCE.md`.

## `tests/fixtures/issabel5/asterisk.sql` (resolved)

The fixture imitates the database dump of an Issabel 5 GUI backup so that the restore test can exercise the name migration. Its table structure and setting identifiers (keywords, values, options) are the functional interface the restore must match, with synthetic values. The descriptive texts it used to carry (setting names, descriptions, categories and notification messages) came from IssabelPBX and FreePBX; they were replaced by Tlania's own wording in a separate commit, and the restore test output is identical before and after. The file now carries the Tlania header with `GPL-2.0-or-later`. Whether bare table structure and identifiers are protectable expression is a legal question: this conclusion is an engineering one and is listed for legal review.
