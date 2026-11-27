from pathlib import Path
from playwright.sync_api import sync_playwright
import os
r=Path(__file__).resolve().parents[1]
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.getenv('CHROMIUM','/usr/bin/chromium'),args=['--no-sandbox']);page=b.new_page(viewport={'width':1440,'height':1000});errors=[];page.on('pageerror',lambda e:errors.append(str(e)));page.set_content((r/'preview.html').read_text());page.get_by_role('heading',name='Freight control centre').wait_for()
 def nav(n): page.locator('#nav').get_by_role('button',name=n,exact=False).click()
 def switch(a): page.locator('#actor').select_option(a)
 def shot(n): page.screenshot(path=str(r/'docs/screenshots'/n),full_page=False)
 def record(n): return page.locator('.record').filter(has=page.get_by_role('heading',name=n,exact=True))
 def confirm(loc): loc.locator('input[type=checkbox]').check()
 shot('shipper.png');nav('Exchange');shot('exchange.png');switch('B1');shot('broker.png');nav('Quotations');q=record('Q-301 · Example Carrier A');q.get_by_text('Negotiate or award',exact=True).click();q.locator('form[data-act=negotiate] input[name=amount]').fill('9500');q.get_by_role('button',name='Request revision').click();switch('C1');nav('Quotations');q=record('Q-301 · Example Carrier A');q.get_by_text('Revise or withdraw',exact=True).click();q.locator('input[name=amount]').fill('9500');q.get_by_role('button',name='Revise quotation').click();switch('B1');nav('Quotations');q=record('Q-301 · Example Carrier A');q.get_by_text('Negotiate or award',exact=True).click();confirm(q.locator('form[data-act=awardVersion]'));q.get_by_role('button',name='Accept quotation').click();assert 'Accepted' in q.inner_text();switch('C1');nav('Shipments');rec=record('SH-1046 · Midrand → Polokwane');rec.locator('select[name=vehicle]').select_option('DEMO-102');rec.locator('select[name=driver]').select_option('D2');rec.get_by_role('button',name='Assign vehicle and driver').click();shot('dispatch.png');switch('D2');nav('Shipments');rec=record('SH-1046 · Midrand → Polokwane');shot('driver.png');forcheck=rec.locator('form[data-act=inspect] input[type=checkbox]');
 for i in range(forcheck.count()): forcheck.nth(i).check()
 rec.get_by_role('button',name='Complete inspection').click()
 for n in ['Collected','In transit','Arrived']:
  confirm(rec.locator('form[data-act=advance]'));rec.get_by_role('button',name='Confirm '+n,exact=True).click()
 confirm(rec.locator('form[data-act=pod]'));rec.get_by_role('button',name='Submit sample proof of delivery').click();switch('S1');nav('Shipments');rec=record('SH-1046 · Midrand → Polokwane');confirm(rec.locator('form[data-act=confirm]'));rec.get_by_role('button',name='Confirm delivery').click();switch('C1');nav('Shipments');rec=record('SH-1046 · Midrand → Polokwane');rec.get_by_role('button',name='Close shipment').click();assert 'Closed' in rec.inner_text();switch('A1');shot('admin.png');nav('Transactions');assert 'BK-1046' in page.locator('#view').inner_text();nav('System health');assert 'Fail' not in page.locator('#view').inner_text();switch('D2')
 for w in [320,390,768,1024,1440]:
  page.set_viewport_size({'width':w,'height':900});assert page.evaluate('document.documentElement.scrollWidth<=innerWidth'),w
  if w==390: shot('mobile.png')
 assert not errors,errors;b.close();print('PASS: Chromium integrated broker-to-driver-to-admin workflow; 5 overview viewport widths')
