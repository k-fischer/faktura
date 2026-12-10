<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# ISO 20022 schemas used in tests

Unmodified official XSDs from the ISO 20022 message catalogue, used by
`tests/Unit/Payment/Sepa/Pain008GeneratorTest.php` to validate generated files.

| File | Source | SHA-256 |
|---|---|---|
| `pain.008.001.08.xsd` | https://www.iso20022.org/sites/default/files/documents/messages/pain/schemas/pain.008.001.08.xsd (downloaded 2026-12-09; byte-identical to https://github.com/raphaelm/python-sepaxml/blob/master/sepaxml/schemas/pain.008.001.08.xsd) | `7edf4e4ce34c47a5567af6a327e22af4ed4007f715822af9f353c94ecc10f5ba` |
| `pain.008.001.02.xsd` | https://www.iso20022.org/sites/default/files/documents/messages/pain/schemas/pain.008.001.02.xsd (downloaded 2026-12-09) | `7900f72a3a0d872a99e5be1c7a94586c59e412bf9781ea4c4e78959f84191cd6` |

ISO 20022 schemas are published by ISO / SWIFT (registration authority) for
free use in implementations of the standard.
