# ebInterface export (Austria)

`OCA\Faktura\Export\EbInterface\EbInterfaceExporter::export($companyId, $documentId)`
returns ebInterface 6.1 XML for a finalized invoice or credit note.
`EbInterfaceWriter` does the mapping and validates the result against the
official XSD (`resources/ebinterface/6p1/Invoice.xsd`) before returning it.
An invalid document never leaves the module.

In the UI a finalized Austrian invoice or correction has a button
"ebInterface herunterladen" next to the ZUGFeRD XML; it calls
`GET /api/companies/{companyId}/documents/{id}/ebinterface`. The file is
generated on demand from the frozen data and not archived, because it is
fully reproducible from the finalized document.

The XSD is passed to libxml as a string (`schemaValidateSource`): inside
Nextcloud an external entity loader blocks all file access by libxml, so
validating against a file path only works in plain unit tests.

ebInterface is the Austrian XML invoice format. It is accepted by
e-rechnung.gv.at (federal government, some states, ÖBB) and by a number of
companies. Version 6.1 is the current release; 7.0 (with an EN 16931 syntax
binding) is announced but not published as of 2026-12. Peppol/UBL is the
alternative route to the public sector and is planned separately (ROADMAP).

## Mapping

| Faktura | ebInterface 6.1 |
|---|---|
| `type = invoice` | `@DocumentType="Invoice"` |
| `type = credit_note` | `@DocumentType="CreditMemo"`, amounts positive |
| referenced invoice of a credit note | `RelatedDocument` (number, date, `Invoice`, comment "Korrektur der Rechnung …") |
| `title` (credit note without title) | `@DocumentTitle` ("Rechnungskorrektur") |
| `language` | `@Language` (ISO 639-1) |
| `number`, `issue_date` | `InvoiceNumber`, `InvoiceDate` |
| `service_date_from/to` | `Delivery/Date` or `Delivery/Period` |
| company snapshot | `Biller` (VAT id, `FurtherIdentification` FN / HG / FASTNR, address) |
| customer snapshot | `InvoiceRecipient` (VAT id, address, contact, `BillersInvoiceRecipientID` = customer number) |
| `buyer_reference` | `InvoiceRecipient/OrderReference/OrderID` (Auftragsreferenz for e-rechnung.gv.at) |
| customer `supplier_number` (frozen in the snapshot) | `Biller/InvoiceRecipientsBillerID` (Lieferantennummer) |
| line `order_position` | `ListLineItem/InvoiceRecipientsOrderReference` with `OrderID` = `buyer_reference` and `OrderPositionNumber` |
| `intro_text`, `outro_text` | `Details/HeaderDescription`, `Details/FooterDescription` |
| lines | `ListLineItem` with `Quantity/@Unit` (UN/ECE Rec 20), `UnitPrice`, `TaxItem`, `LineItemAmount` (net) |
| line discount | `ReductionListLineItem` (`BaseAmount`, `Percentage`, `Amount`) |
| `document_taxes` | `Tax/TaxItem` (`TaxableAmount`, `TaxPercent/@TaxCategoryCode`, `TaxAmount`) |
| gross total | `TotalGrossAmount` = `PayableAmount` |
| company IBAN/BIC (invoices only) | `PaymentMethod/UniversalBankTransaction`, `PaymentReference` = invoice number |
| `due_date` | `PaymentConditions/DueDate` |

Details:

- **Missing VAT id:** ebInterface requires `VATIdentificationNumber`; the
  documented placeholder `ATU00000000` is used (also for B2C customers).
- **Small business (§ 6 Abs. 1 Z 27 UStG):** `TaxCategoryCode="E"`, 0 %,
  the country module's small business note as `TaxItem/Comment` (the
  ebInterface documentation shows exactly this example).
- **Tax category codes:** EN 16931 and our database use `S` for every
  positive rate. ebInterface recommends `S` for the standard rate and `AA`
  for reduced rates (10 %, 13 %, 4.9 %). The rate key of the line (or the
  country module's rate table for the date of supply) decides.
- **Decimals:** `Quantity` and `UnitPrice` allow 4 decimals. Unit prices
  with 5–6 decimals are written exactly as price per 10 or 100 units
  (`UnitPrice/@BaseQuantity`). Quantities with more than 4 decimals are
  rejected (`EInvoiceException`, reason `quantity`).
- **Consistency:** the export never recalculates. It refuses documents whose
  stored totals do not match their lines and VAT breakdown.
- **Credit notes** carry no `PaymentMethod`, since the biller pays.

## Open questions

- **Cancellation vs. correction:** ebInterface has `CancelledOriginalDocument`
  ("this document cancels an earlier one"). We always use `RelatedDocument`,
  because we do not distinguish a full cancellation ("Stornorechnung") from
  a partial correction yet, and because it is unclear whether a recipient
  treats `CancelledOriginalDocument` as "void the original" or "this replaces
  the original". To be decided once storno and correction are separate flows.
- **Credit memos at e-rechnung.gv.at:** to be verified with a test upload
  whether the federal portal accepts `CreditMemo` with positive amounts and
  how it books it.
- **Public sector fields:** invoices to the federal administration need the
  supplier number the agency assigned ("Lieferantennummer", customer field
  "Our supplier number") and an Auftragsreferenz (buyer reference). When the
  Auftragsreferenz is a purchase order number, the agency also expects the
  order position number per line (line field "Order position"). Which
  reference type applies is decided by the agency; Faktura only checks that
  an order position is never written without an Auftragsreferenz. The exact
  portal rules (format of the reference, when positions are mandatory) are
  checked by e-rechnung.gv.at on upload and are part of the planned test
  upload.
- **Date of supply:** if a document has no service date, no `Delivery` is
  written. § 11 Abs. 1 Z 4 UStG requires the date of supply; whether "date of
  supply = invoice date" may be implied must be settled in the country
  specific mandatory field check before finalization, not in the export.
- **Schema license:** the XSD is published without an explicit license (WKO
  says "free to use"); we bundle it unmodified for validation.
- Only XSD validation is automated. The business rules of the ebInterface
  documentation (e.g. sum checks) are covered by our own consistency check;
  an additional check with an official validator is still to be done.
