import os, subprocess, sys, time, re, requests, json
REPO=os.environ.get('REPO', os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))); B='http://127.0.0.1:8000'
def sql(q): return subprocess.run(['mysql','engage','-N','-B','-e',q],capture_output=True,text=True).stdout.strip()
srv=subprocess.Popen(['php','-d','opcache.enable=0','-S','127.0.0.1:8000','index.php'],cwd=REPO,stdout=open('/tmp/sm.log','w'),stderr=subprocess.STDOUT); time.sleep(1.5)
cfgp=REPO+'/includes/config.php'; cfg=open(cfgp).read()
ok=bad=0
def T(n,c,x=''):
    global ok,bad
    if c: ok+=1
    else: bad+=1; print('FAIL',n,str(x)[:200])
try:
    open(cfgp,'w').write(cfg.replace("'two_factor_required'     => true","'two_factor_required'     => false")); time.sleep(2.5)
    sql("DELETE FROM members; DELETE FROM member_strikes; DELETE FROM member_bulk_recipients; DELETE FROM member_bulk_emails; DELETE FROM rate_limit_hits")
    for mid,name,em,ch,st in [('A00000001','Asha Verma','asha@example.org','generic','active'),('A00000002','Bilal Khan','bilal@example.org','generic','active'),('A00000003','Chitra Rao','chitra@example.org','generic','active'),('A00000005','Esha Gupta','esha@example.org','generic','active'),('A00000004','Dev Anand','dev@example.org','generic','expired')]:
        sql(f"INSERT INTO members (member_id,email,full_name,chapter,status,expires_at) VALUES ('{mid}','{em}','{name}','{ch}','{st}',DATE_ADD(NOW(),INTERVAL 1 YEAR))")
    sql("INSERT INTO member_strikes (member_id,reason,struck_by,struck_at) VALUES ('A00000005','x','t',NOW())")
    s=requests.Session(); g=lambda p,**k: s.get(B+p,allow_redirects=False,**k); p=lambda p_,d=None,**k: s.post(B+p_,data=d,allow_redirects=False,**k)
    tok=re.search(r'name="csrf_token" value="([^"]+)"',g('/admin/login').text).group(1)
    r=p('/admin/login',{'csrf_token':tok,'email':'owner@example.org','password':'OwnerPass123'}); T('login',r.status_code==302 and 'dashboard' in r.headers['Location'],r.headers.get('Location'))
    # signed-out preview
    r=requests.post(B+'/admin/email-member?preview=1',data={'message':'x'}); T('preview signed out is 401 JSON',r.status_code==401 and r.json()['ok'] is False,r.status_code)
    pg=g('/admin/email-member?member=A00000001'); T('email-member renders',pg.status_code==200 and 'id="em-live"' in pg.text and 'email-member.js' in pg.text,pg.status_code)
    csrf=re.search(r'name="csrf_token" value="([^"]+)"',pg.text).group(1)
    base={'csrf_token':csrf,'member_id':'A00000001','subject':'Hi','message':"Dear '''friend'''",'doc_type':'support_letter','doc_other':''}
    r=p('/admin/email-member?preview=1',base); j=r.json(); T('live preview 200',r.status_code==200 and j['ok'] and 'Asha' in j['html'] and '<strong>friend</strong>' in j['html'],r.text[:100])
    r=p('/admin/email-member?preview=1',dict(base,has_file='1')); T('preview shows final attachment name',r.json().get('file')=='Asha Verma - Support Letter.pdf',r.text[:100])
    r=p('/admin/email-member?preview=1',dict(base,csrf_token='bad')); T('bad CSRF is 403',r.status_code==403)
    r=p('/admin/email-member?preview=1',dict(base,message='m'*5001)); T('too long is 422',r.status_code==422)
    r=p('/admin/email-member?preview=1',dict(base,member_id='A00000005')); T('struck-off member is 422',r.status_code==422)
    T('preview wrote no audit row',sql("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'member.message%'")=='0')
    T('typed text not in the error log', "Dear '''friend'''" not in (open(REPO+'/app_errors.log').read() if __import__('os').path.exists(REPO+'/app_errors.log') else ''))
    # organizer cannot use preview
    s2=requests.Session(); t2=re.search(r'name="csrf_token" value="([^"]+)"',s2.get(B+'/admin/login').text).group(1)
    s2.post(B+'/admin/login',data={'csrf_token':t2,'email':'org@example.org','password':'OrganizerPass1'},allow_redirects=False)
    r=s2.post(B+'/admin/email-member?preview=1',data=base); T('wrong role is 403 JSON',r.status_code==403 and r.json()['ok'] is False,r.status_code)
    # bulk
    pg=g('/admin/email-bulk'); T('email-bulk renders',pg.status_code==200 and 'name="attachment"' in pg.text and 'email-bulk.js' in pg.text,pg.status_code)
    csrf=re.search(r'name="csrf_token" value="([^"]+)"',pg.text).group(1)
    r=p('/admin/email-bulk',{'csrf_token':csrf,'act':'list','audience':'all','subject':'S','message':'M'}); t=r.text
    T('list shows eligible members only',r.status_code==200 and 'Asha Verma' in t and 'Bilal Khan' in t and 'Chitra Rao' in t and 'Esha Gupta' not in t and 'Dev Anand' not in t,r.status_code)
    T('all boxes start ticked',t.count('name="pick[]"')==3 and t.count(' checked')>=3)
    pdf=b'%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n'
    form={'csrf_token':csrf,'act':'preview','audience':'all','subject':'Notice','message':"Hello '''all'''",'doc_type':'other','doc_other':'Notice','mode':'picked','pick_audience':'all','pick[]':['A00000001','A00000003','A00000005','A00000004']}
    r=p('/admin/email-bulk',form,files={'attachment':('x.pdf',pdf,'application/pdf')}); T('preview counts only valid picks',r.status_code==200 and 'Sent to 2 members' in r.text and 'Notice' in r.text,re.findall(r'Sent to \d+ members',r.text))
    sub=re.search(r'name="submit_token" value="([^"]+)"',r.text); csrf2=re.search(r'name="csrf_token" value="([^"]+)"',r.text).group(1)
    r=p('/admin/email-bulk',dict(form,act='queue',csrf_token=csrf2,submit_token=sub.group(1) if sub else ''),files={'attachment':('x.pdf',pdf,'application/pdf')}); T('queue redirects',r.status_code==302,(r.status_code,r.text[:150]))
    row=sql("SELECT id,total,attachment_path,doc_type FROM member_bulk_emails ORDER BY id DESC LIMIT 1").split('\t'); T('queued: 2 recipients, PDF recorded',row[1]=='2' and row[2].startswith('uploads/bulk_email/bulk_') and row[3]=='other',row)
    import os; T('PDF is on disk',os.path.isfile(REPO+'/'+row[2]))
    T('only the valid people are recipients',sql(f"SELECT GROUP_CONCAT(member_id ORDER BY member_id) FROM member_bulk_recipients WHERE bulk_id={row[0]}")=='A00000001,A00000003')
    r=p('/admin/email-bulk',dict(form,act='queue',csrf_token=csrf2,submit_token='',**{'pick[]':['A00000005']})); T('nobody valid picked is refused',r.status_code==200 and 'Tick at least one' in r.text,r.status_code)
    r=p('/admin/email-bulk',dict(form,act='preview'),files={'attachment':('x.pdf',b'not a pdf at all',  'application/pdf')}); T('a fake PDF is refused',r.status_code==200 and 'Only a PDF' in r.text,r.text[:0])
    pg=g('/admin/email-bulk'); cs=re.search(r'name="csrf_token" value="([^"]+)"',pg.text).group(1)
    sb=re.findall(r'name="submit_token" value="([^"]+)"',pg.text)
    r=p('/admin/email-bulk',{'csrf_token':cs,'act':'cancel','id':row[0],'submit_token':sb[-1] if sb else ''}); 
    T('cancel removes the PDF',(not os.path.isfile(REPO+'/'+row[2])) and sql(f"SELECT status FROM member_bulk_emails WHERE id={row[0]}")=='cancelled',(r.status_code,sql(f"SELECT status FROM member_bulk_emails WHERE id={row[0]}")))
finally:
    open(cfgp,'w').write(cfg); srv.terminate(); print('SMOKE:','OK' if bad==0 else 'FAILED',f'({ok} passed, {bad} failed)')
    if bad: sys.exit(1)
