# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Fills a fresh Nextcloud with fictional demo data for screenshots
# (screenshots/, App Store page): a company, customers, articles, invoices,
# quotes, payments, expenses and a recurring invoice. Dates are fixed in
# autumn 2026. Usage: python3 build-tools/demo-data.py [http://localhost:8100]
# (user admin/admin, Faktura enabled, no company yet).
import base64, json, sys, urllib.request, urllib.error

BASE = (sys.argv[1] if len(sys.argv) > 1 else 'http://localhost:8100').rstrip('/') + '/apps/faktura/api'
AUTH = 'Basic ' + base64.b64encode(b'admin:admin').decode()


def req(method, path, body=None):
    data = json.dumps(body).encode() if body is not None else None
    r = urllib.request.Request(BASE + path, data=data, method=method, headers={
        'Authorization': AUTH, 'OCS-APIRequest': 'true', 'Content-Type': 'application/json', 'Accept': 'application/json'})
    try:
        with urllib.request.urlopen(r) as resp:
            raw = resp.read()
            return json.loads(raw) if raw else None
    except urllib.error.HTTPError as e:
        print(method, path, e.code, e.read().decode()[:800], file=sys.stderr)
        raise


company = req('POST', '/companies', {
    'name': 'Studio Lindner', 'legalForm': 'e.U.', 'countryCode': 'AT', 'street': 'Neubaugasse 12/4', 'postalCode': '1070',
    'city': 'Wien', 'vatId': 'ATU12345678', 'email': 'hallo@studio-lindner.test', 'phone': '+43 1 234 56 78',
    'website': 'https://studio-lindner.test', 'iban': 'AT611904300234573201', 'bic': 'BKAUATWW', 'bankName': 'Bank Austria',
    'registerCourt': 'Handelsgericht Wien', 'registerNumber': 'FN 123456a'})
C = company['id']
print('company', C)

customers = {}
for c in [
    {'name': 'Bergblick Hotel GmbH', 'countryCode': 'AT', 'street': 'Seestraße 8', 'postalCode': '5700', 'city': 'Zell am See', 'vatId': 'ATU87654321', 'email': 'buchhaltung@bergblick.test', 'contactName': 'Martina Hofer', 'paymentTermsDays': 14},
    {'name': 'Kaffeerösterei Brandl OG', 'countryCode': 'AT', 'street': 'Lendkai 31', 'postalCode': '8020', 'city': 'Graz', 'email': 'office@brandl-kaffee.test', 'contactName': 'Thomas Brandl', 'paymentTermsDays': 14},
    {'name': 'Nordlicht Software GmbH', 'countryCode': 'DE', 'street': 'Speicherstadt 4', 'postalCode': '20457', 'city': 'Hamburg', 'vatId': 'DE123456789', 'email': 'rechnungen@nordlicht.test', 'contactName': 'Jana Petersen', 'paymentTermsDays': 30},
    {'name': 'Tischlerei Gruber', 'countryCode': 'AT', 'street': 'Dorfplatz 3', 'postalCode': '6020', 'city': 'Innsbruck', 'email': 'gruber@tischlerei.test', 'contactName': 'Josef Gruber', 'paymentTermsDays': 14},
    {'name': 'Verein Kulturraum Ottakring', 'countryCode': 'AT', 'street': 'Thaliastraße 50', 'postalCode': '1160', 'city': 'Wien', 'email': 'kassa@kulturraum.test', 'paymentTermsDays': 14},
    {'name': 'Praxis Dr. Sommer', 'countryCode': 'DE', 'street': 'Marienplatz 1', 'postalCode': '80331', 'city': 'München', 'email': 'praxis@sommer.test', 'contactName': 'Dr. Eva Sommer', 'paymentTermsDays': 14},
]:
    customers[c['name']] = req('POST', f'/companies/{C}/customers', c)['id']

articles = {}
for a in [
    {'name': 'Webentwicklung', 'articleNumber': 'DEV', 'unitCode': 'HUR', 'unitPrice': '95'},
    {'name': 'UX-/UI-Design', 'articleNumber': 'UX', 'unitCode': 'HUR', 'unitPrice': '90'},
    {'name': 'Hosting & Wartung', 'articleNumber': 'HOST', 'unitCode': 'MON', 'unitPrice': '49', 'description': 'Hosting, Updates, Backups'},
    {'name': 'Workshop (Tagessatz)', 'articleNumber': 'WS', 'unitCode': 'DAY', 'unitPrice': '880'},
    {'name': 'Fotoshooting Produkte', 'articleNumber': 'FOTO', 'unitCode': 'C62', 'unitPrice': '450'},
]:
    articles[a['name']] = req('POST', f'/companies/{C}/articles', a)['id']


def line(article, qty, price=None, unit=None, name=None, desc=None):
    l = {'articleId': articles.get(article), 'name': name or article, 'quantity': str(qty),
         'unitCode': unit or {'Webentwicklung': 'HUR', 'UX-/UI-Design': 'HUR', 'Hosting & Wartung': 'MON', 'Workshop (Tagessatz)': 'DAY'}.get(article, 'C62'),
         'unitPrice': str(price or {'Webentwicklung': 95, 'UX-/UI-Design': 90, 'Hosting & Wartung': 49, 'Workshop (Tagessatz)': 880, 'Fotoshooting Produkte': 450}[article])}
    if desc:
        l['description'] = desc
    return l


def doc(type_, customer, date, title, lines, finalize=False, paid=None, service=None, intro=None):
    body = {'type': type_, 'customerId': customers[customer], 'issueDate': date, 'title': title, 'lines': lines}
    if service:
        body['serviceDateFrom'], body['serviceDateTo'] = service
    if intro:
        body['introText'] = intro
    d = req('POST', f'/companies/{C}/documents', body)
    d = d.get('document', d)
    if finalize:
        req('POST', f'/companies/{C}/documents/{d["id"]}/finalize', {})
        full = req('GET', f'/companies/{C}/documents/{d["id"]}')
        doc_ = full.get('document', full)
        if paid:
            req('POST', f'/companies/{C}/documents/{d["id"]}/payments', {'amount': f"{doc_['grossTotal'] / 100:.2f}", 'paidOn': paid, 'method': 'transfer'})
    return d['id']


doc('invoice', 'Bergblick Hotel GmbH', '2026-09-08', 'Relaunch Website – Teilrechnung 1', [line('UX-/UI-Design', 24), line('Webentwicklung', 32)], True, '2026-09-19', ('2026-08-01', '2026-08-31'))
doc('invoice', 'Kaffeerösterei Brandl OG', '2026-09-22', 'Onlineshop Produktfotos', [line('Fotoshooting Produkte', 2), line('Webentwicklung', 6)], True, '2026-10-02')
doc('invoice', 'Nordlicht Software GmbH', '2026-10-06', 'Design-System Workshop', [line('Workshop (Tagessatz)', 2), line('UX-/UI-Design', 10)], True, '2026-10-30')
doc('invoice', 'Bergblick Hotel GmbH', '2026-10-15', 'Relaunch Website – Teilrechnung 2', [line('Webentwicklung', 48), line('UX-/UI-Design', 8)], True, '2026-10-27', ('2026-09-01', '2026-09-30'))
doc('invoice', 'Tischlerei Gruber', '2026-10-28', 'Visitenkarten-Website', [line('Webentwicklung', 14), line('Hosting & Wartung', 12, name='Hosting & Wartung (Jahrespaket)')], True, '2026-11-08')
doc('invoice', 'Verein Kulturraum Ottakring', '2026-11-04', 'Programmseite & Ticketlink', [line('Webentwicklung', 9)], True)
doc('invoice', 'Praxis Dr. Sommer', '2026-11-12', 'Barrierefreiheits-Check', [line('UX-/UI-Design', 12)], True, '2026-11-20')
doc('invoice', 'Bergblick Hotel GmbH', '2026-11-20', 'Relaunch Website – Schlussrechnung', [line('Webentwicklung', 26), line('UX-/UI-Design', 6), line('Hosting & Wartung', 1)], True, None, ('2026-10-01', '2026-11-15'))
doc('invoice', 'Nordlicht Software GmbH', '2026-12-01', 'Komponentenbibliothek Sprint 1', [line('Webentwicklung', 40), line('UX-/UI-Design', 12)], True, None, ('2026-11-01', '2026-11-30'))
maintenance = doc('invoice', 'Kaffeerösterei Brandl OG', '2026-12-09', 'Wartung Dezember', [line('Hosting & Wartung', 1), line('Webentwicklung', 3, desc='Plugin-Updates, Checkout-Fehler behoben')], True)
quotes = [doc('quote', 'Praxis Dr. Sommer', '2026-12-03', 'Neue Website mit Terminbuchung',
    [line('UX-/UI-Design', 20), line('Webentwicklung', 45), line('Fotoshooting Produkte', 1, name='Fotoshooting Praxisräume'), line('Hosting & Wartung', 12)],
    intro='Sehr geehrte Frau Dr. Sommer,\n\nvielen Dank für das nette Gespräch. Gerne biete ich Ihnen an:'),
          doc('quote', 'Tischlerei Gruber', '2026-12-10', 'Erweiterung Referenzgalerie', [line('Webentwicklung', 10), line('Fotoshooting Produkte', 1)])]
draft = doc('invoice', 'Nordlicht Software GmbH', '2026-12-11', 'Komponentenbibliothek Sprint 2',
            [line('Webentwicklung', 36), line('UX-/UI-Design', 10), line('Workshop (Tagessatz)', 1, desc='Übergabe an das Entwicklerteam')], service=('2026-12-01', '2026-12-31'))
print('draft', draft)

for e in [
    {'supplierName': 'A1 Telekom Austria AG', 'supplierCountry': 'AT', 'receiptNumber': 'A1-2026-11-0042', 'receiptDate': '2026-11-03', 'paidOn': '2026-11-05', 'paymentMethod': 'direct_debit', 'lines': [{'category': 'telecom', 'description': 'Internet & Mobil November', 'amount': '59.90', 'vatRate': '20'}]},
    {'supplierName': 'Hetzner Online GmbH', 'supplierCountry': 'DE', 'receiptNumber': 'R0024511', 'receiptDate': '2026-11-01', 'paidOn': '2026-11-01', 'paymentMethod': 'card', 'lines': [{'category': 'office', 'description': 'Server CX32', 'amount': '16.18', 'vatRate': '0'}]},
    {'supplierName': 'Coworking Neubau', 'supplierCountry': 'AT', 'receiptNumber': 'CW-1126', 'receiptDate': '2026-11-01', 'paidOn': '2026-11-02', 'paymentMethod': 'transfer', 'lines': [{'category': 'rent', 'description': 'Fixdesk November', 'amount': '290.00', 'vatRate': '20'}]},
    {'supplierName': 'ÖBB-Personenverkehr AG', 'supplierCountry': 'AT', 'receiptNumber': 'OEBB-77812', 'receiptDate': '2026-11-19', 'paidOn': '2026-11-19', 'paymentMethod': 'card', 'lines': [{'category': 'travel', 'description': 'Wien–Zell am See, Kundentermin', 'amount': '89.80', 'vatRate': '10'}]},
    {'supplierName': 'Adobe Systems Software Ireland', 'supplierCountry': 'IE', 'receiptNumber': 'IEE2026-118822', 'receiptDate': '2026-12-02', 'paidOn': '2026-12-02', 'paymentMethod': 'card', 'lines': [{'category': 'office', 'description': 'Creative Cloud Dezember', 'amount': '66.45', 'vatRate': '0'}]},
]:
    e['amountsAreGross'] = True
    ex = req('POST', f'/companies/{C}/expenses', e)
    ex = ex.get('expense', ex)
    req('POST', f'/companies/{C}/expenses/{ex["id"]}/book', {})

# Recurring: monthly maintenance for the coffee roaster, from the last invoice
req('POST', f'/companies/{C}/recurring', {'documentId': maintenance, 'frequency': 'monthly', 'startDate': '2027-01-01', 'mode': 'finalize'})
for quote in quotes:
    req('POST', f'/companies/{C}/documents/{quote}/status', {'status': 'sent'})
print('done')
