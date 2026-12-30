import base64, hashlib, hmac, re, struct, subprocess, sys, time, os
import requests

REPO = os.environ.get('REPO', os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
BASE = 'http://127.0.0.1:8000'
CFG = REPO + '/includes/config.php'

ok = bad = 0
def T(name, cond, extra=''):
    global ok, bad
    if cond: ok += 1
    else:
        bad += 1
        print('FAIL:', name, str(extra)[:300])

def sql(q):
    r = subprocess.run(['mysql', 'engage', '-N', '-B', '-e', q], capture_output=True, text=True)
    if r.returncode: print('SQL ERROR', r.stderr)
    return r.stdout.strip()

# ---- an independent TOTP (RFC 6238), so the PHP one is checked against another implementation
def totp(secret_b32, step=None):
    s = secret_b32.replace(' ', '').upper()
    key = base64.b32decode(s + '=' * (-len(s) % 8))
    step = int(time.time() // 30) if step is None else step
    h = hmac.new(key, struct.pack('>Q', step), hashlib.sha1).digest()
    o = h[19] & 15
    n = ((h[o] & 0x7f) << 24) | (h[o+1] << 16) | (h[o+2] << 8) | h[o+3]
    return str(n % 10**6).zfill(6)

class C:
    def __init__(self):
        self.s = requests.Session()
    def get(self, path, **kw):
        return self.s.get(BASE + path, allow_redirects=False, **kw)
    def post(self, path, data=None, **kw):
        return self.s.post(BASE + path, data=data, allow_redirects=False, **kw)
    @staticmethod
    def csrf(html):
        m = re.search(r'name="csrf_token" value="([^"]+)"', html); return m.group(1) if m else ''
    @staticmethod
    def submit(html):
        m = re.search(r'name="submit_token" value="([^"]+)"', html); return m.group(1) if m else ''
    def login(self, email, password, remember=False, nxt=None):
        r = self.get('/admin/login'); tok = self.csrf(r.text)
        d = {'csrf_token': tok, 'email': email, 'password': password, 'next': nxt or '/admin/dashboard'}
        if remember: d['remember'] = '1'
        return self.post('/admin/login', d)
    def loc(self, r): return r.headers.get('Location', '')

def reset_state():
    for t in ['admin_recovery_codes', 'admin_2fa', 'remember_tokens', 'rate_limit_hits', 'admin_invites', 'audit_log']:
        sql('DELETE FROM ' + t)

server = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-S', '127.0.0.1:8000', 'index.php'], cwd=REPO, stdout=open('/tmp/php-server.log', 'w'), stderr=subprocess.STDOUT)
time.sleep(1.5)
try:
    reset_state()
    OWNER, OPW = 'owner@example.org', 'OwnerPass123'
    FIN, FPW = 'fin@example.org', 'FinancePass1'
    ORG, GPW = 'org@example.org', 'OrganizerPass1'

    # ======================================================================== 1. a wrong password
    c = C()
    r = c.login(OWNER, 'nope-nope-nope')
    T('wrong password: stays on the login page', r.status_code == 200 and 'Incorrect email or password' in r.text, r.status_code)

    # ======================================================================== 2. owner, first sign-in: forced set-up
    c = C()
    r = c.login(OWNER, OPW)
    T('owner password OK: sent to the 2FA step, not the dashboard', r.status_code == 302 and '/admin/2fa' in c.loc(r), c.loc(r))
    r = c.get('/admin/dashboard')
    T('a password alone gives NO session (dashboard bounces to login)', r.status_code == 302 and '/admin/login' in c.loc(r), (r.status_code, c.loc(r)))
    r = c.get('/admin/team')
    T('...nor the team page', r.status_code == 302 and '/admin/login' in c.loc(r))
    r = c.get('/admin/security')
    T('...nor account security', r.status_code == 302 and '/admin/login' in c.loc(r))

    r = c.get('/admin/2fa')
    T('set-up page shown', r.status_code == 200 and 'Set up two-factor sign-in' in r.text)
    T('set-up page has a QR code', '<svg' in r.text and 'tf-qr' in r.text)
    m = re.search(r'class="tf-key">([A-Z2-7 ]+)<', r.text)
    secret = m.group(1).replace(' ', '') if m else ''
    T('set-up page shows a 32-character key', len(secret) == 32, secret)
    tok = c.csrf(r.text)

    r = c.post('/admin/2fa', {'csrf_token': tok, 'code': '000000', 'next': '/admin/dashboard'})
    T('wrong first code is refused', r.status_code == 200 and 'not right' in r.text)
    T('and nothing was saved', sql('SELECT COUNT(*) FROM admin_2fa') == '0')
    r = c.get('/admin/dashboard')
    T('and still no session', r.status_code == 302)

    setup_code = totp(secret)   # kept for the replay check: a later totp(secret) may be a new, unused code
    r = c.post('/admin/2fa', {'csrf_token': tok, 'code': setup_code, 'next': '/admin/dashboard'})
    T('right first code: on to the recovery codes', r.status_code == 302 and c.loc(r).endswith('/admin/security'), c.loc(r))
    r = c.get('/admin/security')
    codes = re.findall(r'<li><code>([A-Z2-9]{5}-[A-Z2-9]{5})</code></li>', r.text)
    T('ten recovery codes shown once', r.status_code == 200 and len(codes) == 10 and 'Save your recovery codes' in r.text, len(codes))
    r2 = c.get('/admin/security')
    T('and never again', not re.findall(r'[A-Z2-9]{5}-[A-Z2-9]{5}</code>', r2.text) and 'Save your recovery codes' not in r2.text)
    T('security page now says On', '<strong>On</strong>' in r2.text)
    T('and cannot be turned off for an owner', 'Turn off' not in r2.text)
    r = c.get('/admin/dashboard')
    T('now signed in', r.status_code == 200)

    # what is stored
    enc = sql("SELECT HEX(secret_enc) FROM admin_2fa WHERE admin_id=1")
    T('secret stored encrypted (not the plain key)', enc != '' and secret.encode().hex().upper() not in enc)
    T('ten hashed recovery codes', sql('SELECT COUNT(*) FROM admin_recovery_codes WHERE admin_id=1') == '10')
    dump = sql('SELECT code_hash FROM admin_recovery_codes')
    T('no recovery code is stored readable', not any(cd.replace('-', '') in dump for cd in codes))
    T('audit: 2fa.enabled recorded', sql("SELECT COUNT(*) FROM audit_log WHERE action='2fa.enabled'") == '1')

    # ======================================================================== 3. signing in with 2FA on
    c = C()
    r = c.login(OWNER, OPW)
    T('next sign-in: 2FA step', r.status_code == 302 and '/admin/2fa' in c.loc(r))
    r = c.get('/admin/2fa')
    T('verify page (no QR)', r.status_code == 200 and 'Authentication code or recovery code' in r.text and '<svg' not in r.text)
    tok = c.csrf(r.text)
    # the very code used to set up must not work again, however long the steps in between took
    r = c.post('/admin/2fa', {'csrf_token': tok, 'code': setup_code, 'next': '/admin/dashboard'})
    T('the code that set it up cannot be used again (replay)', r.status_code == 200 and 'not right' in r.text, r.status_code)
    r = c.get('/admin/dashboard')
    T('...so still no session', r.status_code == 302)
    nxt = totp(secret, int(time.time() // 30) + 1)
    r = c.post('/admin/2fa', {'csrf_token': tok, 'code': nxt, 'next': '/admin/dashboard'})
    T('the next code works', r.status_code == 302 and c.loc(r).endswith('/admin/dashboard'), (r.status_code, c.loc(r)))
    T('signed in', c.get('/admin/dashboard').status_code == 200)
    # the same code again from another browser
    c2 = C(); c2.login(OWNER, OPW); t2 = c2.csrf(c2.get('/admin/2fa').text)
    r = c2.post('/admin/2fa', {'csrf_token': t2, 'code': nxt, 'next': '/admin/dashboard'})
    T('a code just used cannot be used by another browser', r.status_code == 200 and 'not right' in r.text)

    # ======================================================================== 4. lockout, kept in the database
    sql('DELETE FROM rate_limit_hits')
    c = C(); c.login(OWNER, OPW); t = c.csrf(c.get('/admin/2fa').text)
    last = None
    for i in range(5):
        last = c.post('/admin/2fa', {'csrf_token': t, 'code': '111111', 'next': '/admin/dashboard'})
    T('5 wrong codes end the sign-in', last.status_code == 302 and '/admin/login' in c.loc(last), (last.status_code, c.loc(last)))
    r = c.get('/admin/login')
    T('...with a message on the login page', 'Too many wrong codes' in r.text)
    c3 = C(); c3.login(OWNER, OPW)               # fresh cookies
    t3 = c3.csrf(c3.get('/admin/2fa').text)
    good = totp(secret, int(time.time() // 30) + 1)
    sql('UPDATE admin_2fa SET last_step = NULL')
    r = c3.post('/admin/2fa', {'csrf_token': t3, 'code': good, 'next': '/admin/dashboard'})
    T('clearing cookies does not reset the limit (even a RIGHT code waits)', r.status_code == 200 and 'Too many wrong codes. Try again' in r.text, r.text[:0] or r.status_code)
    T('...and it gives no session', c3.get('/admin/dashboard').status_code == 302)
    sql('DELETE FROM rate_limit_hits')

    # ======================================================================== 5. recovery code
    c = C(); c.login(OWNER, OPW); t = c.csrf(c.get('/admin/2fa').text)
    r = c.post('/admin/2fa', {'csrf_token': t, 'code': codes[0].lower().replace('-', ' '), 'next': '/admin/dashboard'})
    T('a recovery code signs in (case and spacing forgiven)', r.status_code == 302 and c.loc(r).endswith('/admin/security'), (r.status_code, c.loc(r)))
    r = c.get('/admin/security')
    T('and the page says one was used', 'signed in with a recovery code' in r.text and 'You have 9 left' in r.text, r.text[:0])
    T('audit: 2fa.recovery_used', sql("SELECT COUNT(*) FROM audit_log WHERE action='2fa.recovery_used'") == '1')
    c = C(); c.login(OWNER, OPW); t = c.csrf(c.get('/admin/2fa').text)
    r = c.post('/admin/2fa', {'csrf_token': t, 'code': codes[0], 'next': '/admin/dashboard'})
    T('the same recovery code does not work twice', r.status_code == 200 and 'not right' in r.text)
    sql('DELETE FROM rate_limit_hits')

    # ======================================================================== 6. remember-me: 30 days, no 2FA on a trusted device, not "recent"
    sql('UPDATE admin_2fa SET last_step = NULL')
    c = C(); c.login(OWNER, OPW, remember=True); t = c.csrf(c.get('/admin/2fa').text)
    r = c.post('/admin/2fa', {'csrf_token': t, 'code': totp(secret), 'next': '/admin/dashboard'})
    T('sign in with remember-me', r.status_code == 302 and c.loc(r).endswith('/admin/dashboard'))
    days = sql("SELECT ROUND(TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at)/86400) FROM remember_tokens WHERE user_id=1 ORDER BY id DESC LIMIT 1")
    T('owner remember-me lasts 30 days, not 6 months', days == '30', days)
    cookies = {k: v for k, v in c.s.cookies.items() if k == 'engage_ra'}
    T('a remember cookie was set', len(cookies) >= 1, list(c.s.cookies.keys()))

    # a new browser holding only the remember cookie
    d = C()
    for k, v in cookies.items(): d.s.cookies.set(k, v)
    r = d.get('/admin/dashboard')
    T('the remembered device is signed in without a code', r.status_code == 200, (r.status_code, d.loc(r)))

    # sensitive action from that session: asks for the password and carries the form
    r = d.get('/admin/team'); tok = d.csrf(r.text); sub = d.submit(r.text)
    T('team page loads', r.status_code == 200 and tok != '' and sub != '')
    form = {'csrf_token': tok, 'submit_token': sub, 'action': 'invite', 'email': 'new.person@example.org', 'roles[]': ['organizer']}
    # the device last confirmed more than 30 days ago, so this action has to ask
    sql("UPDATE remember_tokens SET confirmed_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY)")
    r = d.post('/admin/team', form)
    T('a sensitive POST from a remembered session asks to confirm', r.status_code == 200 and 'Confirm your password' in r.text, (r.status_code, r.text[:100]))
    T('the confirm page repeats the form', 'name="email" value="new.person@example.org"' in r.text and 'name="roles[]" value="organizer"' in r.text and 'name="action" value="invite"' in r.text)
    T('it asks for the code too (2FA is on)', 'name="reauth_code"' in r.text)
    T('and nothing was done yet', sql("SELECT COUNT(*) FROM admin_invites") == '0')

    # wrong password
    f2 = dict(form); f2.update({'reauth_password': 'wrong-wrong', 'reauth_code': '123456'})
    r = d.post('/admin/team', f2)
    T('wrong password: prompted again with an error', r.status_code == 200 and 'not right' in r.text and sql("SELECT COUNT(*) FROM admin_invites") == '0')
    # wrong code with right password
    f2 = dict(form); f2.update({'reauth_password': OPW, 'reauth_code': '000000'})
    r = d.post('/admin/team', f2)
    T('right password, wrong code: refused', r.status_code == 200 and 'not right' in r.text and sql("SELECT COUNT(*) FROM admin_invites") == '0')
    # right both
    sql('UPDATE admin_2fa SET last_step = NULL')
    f2 = dict(form); f2.update({'reauth_password': OPW, 'reauth_code': totp(secret)})
    r = d.post('/admin/team', f2)
    T('confirmed: the SAME request goes through', r.status_code == 302 and d.loc(r).endswith('/admin/team'), (r.status_code, d.loc(r)))
    T('the invitation was created once', sql("SELECT COUNT(*) FROM admin_invites WHERE email='new.person@example.org'") == '1')
    # now fresh: next sensitive post needs no prompt
    r = d.get('/admin/team'); tok = d.csrf(r.text); sub = d.submit(r.text)
    r = d.post('/admin/team', {'csrf_token': tok, 'submit_token': sub, 'action': 'invite', 'email': 'second@example.org', 'roles[]': ['organizer']})
    T('after confirming, the next sensitive action needs no prompt', r.status_code == 302, (r.status_code, r.text[:80]))

    # forged / double requests do not get a prompt that bypasses anything
    d2 = C()
    for k, v in cookies.items(): d2.s.cookies.set(k, v)
    d2.get('/admin/dashboard')
    r = d2.post('/admin/team', {'action': 'invite', 'email': 'x@example.org', 'roles[]': ['organizer'], 'csrf_token': 'forged'})
    T('a forged request is refused before any prompt', 'Confirm your password' not in r.text and sql("SELECT COUNT(*) FROM admin_invites WHERE email='x@example.org'") == '0')

    # the 30-day cap, whatever the cookie says
    sql("UPDATE remember_tokens SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY)")
    e = C()
    for k, v in cookies.items(): e.s.cookies.set(k, v)
    r = e.get('/admin/dashboard')
    T('an owner remember-cookie older than 30 days is refused', r.status_code == 302 and '/admin/login' in e.loc(r), (r.status_code, e.loc(r)))
    T('and the token is dropped', sql("SELECT COUNT(*) FROM remember_tokens WHERE user_id=1") == '0')

    # ======================================================================== 7. enforcement inside check()
    sql('UPDATE admin_2fa SET last_step = NULL')
    c = C(); c.login(OWNER, OPW); t = c.csrf(c.get('/admin/2fa').text)
    c.post('/admin/2fa', {'csrf_token': t, 'code': totp(secret), 'next': '/admin/dashboard'})
    T('owner signed in', c.get('/admin/dashboard').status_code == 200)
    sql('DELETE FROM admin_recovery_codes WHERE admin_id=1'); sql('DELETE FROM admin_2fa WHERE admin_id=1')
    r = c.get('/admin/dashboard')
    T('2FA removed while signed in: the very next request ends the session', r.status_code == 302 and '/admin/login' in c.loc(r), (r.status_code, c.loc(r)))
    T('...on every page (team)', c.get('/admin/team').status_code == 302)
    r = c.login(OWNER, OPW)
    T('...and the next sign-in is forced into set-up', '/admin/2fa' in c.loc(r) and 'Set up two-factor' in c.get('/admin/2fa').text)

    # ======================================================================== 8. finance is forced too; a plain organizer is not
    f = C(); r = f.login(FIN, FPW)
    T('finance: forced to 2FA', r.status_code == 302 and '/admin/2fa' in f.loc(r))
    T('finance: no session yet', f.get('/finance').status_code == 302)
    o = C(); r = o.login(ORG, GPW)
    T('organizer: signs straight in (2FA optional)', r.status_code == 302 and '/admin/dashboard' in o.loc(r), o.loc(r))
    T('organizer: dashboard', o.get('/admin/dashboard').status_code == 200)
    r = o.get('/admin/security')
    T('organizer: security page offers to turn it on', r.status_code == 200 and 'optional for your role' in r.text and 'tf-qr' in r.text)
    m = re.search(r'class="tf-key">([A-Z2-7 ]+)<', r.text); osecret = m.group(1).replace(' ', '')
    tok, sub = o.csrf(r.text), o.submit(r.text)
    r = o.post('/admin/security', {'csrf_token': tok, 'submit_token': sub, 'action': 'enable', 'password': 'bad-password', 'code': totp(osecret)})
    T('enabling needs the right password', r.status_code == 200 and 'not right' in r.text and sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=3") == '0')
    r = o.get('/admin/security'); tok, sub = o.csrf(r.text), o.submit(r.text)
    r = o.post('/admin/security', {'csrf_token': tok, 'submit_token': sub, 'action': 'enable', 'password': GPW, 'code': '000000'})
    T('enabling needs a right code', r.status_code == 200 and 'not right' in r.text and sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=3") == '0')
    r = o.get('/admin/security'); tok, sub = o.csrf(r.text), o.submit(r.text)
    r = o.post('/admin/security', {'csrf_token': tok, 'submit_token': sub, 'action': 'enable', 'password': GPW, 'code': totp(osecret)})
    T('organizer enables it', r.status_code == 302 and sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=3") == '1', (r.status_code, o.loc(r)))
    r = o.get('/admin/security')
    ocodes = re.findall(r'<li><code>([A-Z2-9]{5}-[A-Z2-9]{5})</code></li>', r.text)
    T('and sees ten recovery codes', len(ocodes) == 10)
    # organizer's next login needs the code
    o2 = C(); r = o2.login(ORG, GPW)
    T('organizer now gets the code step', '/admin/2fa' in o2.loc(r))
    # turn it off (allowed for organizer)
    r = o.get('/admin/security'); tok, sub = o.csrf(r.text), o.submit(r.text)
    sql('UPDATE admin_2fa SET last_step = NULL WHERE admin_id=3')
    r = o.post('/admin/security', {'csrf_token': tok, 'submit_token': sub, 'action': 'disable', 'password': GPW, 'code': totp(osecret)})
    T('organizer can turn it off', r.status_code == 302 and sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=3") == '0' and sql("SELECT COUNT(*) FROM admin_recovery_codes WHERE admin_id=3") == '0')

    # 9. owner resets someone else's 2FA finance sets up (forced), then owner resets it
    f = C(); f.login(FIN, FPW); ft = f.csrf(f.get('/admin/2fa').text)
    page = f.get('/admin/2fa').text
    fsecret = re.search(r'class="tf-key">([A-Z2-7 ]+)<', page).group(1).replace(' ', '')
    f.post('/admin/2fa', {'csrf_token': ft, 'code': totp(fsecret), 'next': '/finance'})
    T('finance set up and signed in', f.get('/finance').status_code == 200, f.get('/finance').status_code)
    sql('UPDATE admin_2fa SET last_step = NULL WHERE admin_id=1')
    c = C(); c.login(OWNER, OPW)
    page = c.get('/admin/2fa').text
    osec = re.search(r'class="tf-key">([A-Z2-7 ]+)<', page).group(1).replace(' ', '')
    c.post('/admin/2fa', {'csrf_token': c.csrf(page), 'code': totp(osec), 'next': '/admin/team'})
    r = c.get('/admin/team')
    T('team page shows a Two-factor column', 'Two-factor' in r.text and 'Reset two-factor' in r.text)
    tok, sub = c.csrf(r.text), c.submit(r.text)
    r = c.post('/admin/team', {'csrf_token': tok, 'submit_token': sub, 'action': 'reset_2fa', 'admin_id': '2'})
    T('owner resets finance 2FA (fresh sign-in: no prompt)', r.status_code == 302 and sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=2") == '0', (r.status_code, r.text[:100]))
    T('audit: 2fa.reset', sql("SELECT COUNT(*) FROM audit_log WHERE action='2fa.reset'") == '1')
    r = f.get('/finance')
    T("the finance person's open session ended at once", r.status_code == 302 and '/admin/login' in f.loc(r), (r.status_code, f.loc(r)))
    r = f.login(FIN, FPW)
    T('and their next sign-in forces set-up again', '/admin/2fa' in f.loc(r))
    # cannot reset yourself from team
    r = c.get('/admin/team'); tok, sub = c.csrf(r.text), c.submit(r.text)
    r = c.post('/admin/team', {'csrf_token': tok, 'submit_token': sub, 'action': 'reset_2fa', 'admin_id': '1'})
    T('an owner cannot reset their own from the team page', sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=1") == '1')

    # ======================================================================== password change from account security
    NEW = 'Organizer-changed-91'
    here, other = C(), C()
    here.login(ORG, GPW, remember=True); other.login(ORG, GPW, remember=True)
    def change(current, new, again=None):
        r = here.get('/admin/security')
        return here.post('/admin/security', {'csrf_token': here.csrf(r.text), 'submit_token': here.submit(r.text),
            'action': 'change_password', 'password': current, 'new_password': new, 'new_password_confirm': again or new})
    T('password: wrong current one is refused', 'password or code is not right' in change('nope-nope', NEW).text)
    T('password: mismatch is refused', 'do not match' in change(GPW, NEW, NEW + 'x').text)
    r = change(GPW, NEW)
    T('password: changed', r.status_code == 302, r.status_code)
    T('password: this session carries on', here.get('/admin/dashboard').status_code == 200)
    T('password: other sessions and remembered devices end', other.get('/admin/dashboard').status_code == 302)
    T('password: this device stays remembered', sql("SELECT COUNT(*) FROM remember_tokens WHERE user_type='admin' AND user_id=3") == '1')
    T('password: the old one no longer signs in', C().login(ORG, GPW).status_code == 200)
    T('password: the new one does', C().login(ORG, NEW).status_code == 302)
    T('audit: password.changed', sql("SELECT COUNT(*) FROM audit_log WHERE action='password.changed'") == '1')

    r = here.get('/admin/security')
    r = here.post('/admin/security', {'csrf_token': here.csrf(r.text), 'submit_token': here.submit(r.text), 'action': 'email_reset'})
    T('password: a reset link is made for the signed-in account', sql('SELECT COUNT(*) FROM password_resets WHERE admin_id=3 AND invalidated_at IS NULL') == '1', (r.status_code, r.headers.get('Location')))
    T('password: restored for the other scripts', change(NEW, GPW).status_code == 302)
    T('password: that also cancels the unused reset link', sql('SELECT COUNT(*) FROM password_resets WHERE admin_id=3 AND invalidated_at IS NULL') == '0')

    # ======================================================================== 10. diagnostics + kill switch + CLI
    r = c.get('/admin/tech-diagnostics')
    T('diagnostics shows two-factor running', r.status_code == 200 and 'Two-factor sign-in (owners and finance)' in r.text and 'Running' in r.text, r.status_code)
    cfg = open(CFG).read()
    if "'two_factor_required'" not in cfg:   # a config.php made before the switch existed
        cfg = cfg.replace("'field_encryption_key'    =>", "'two_factor_required'     => true,\n        'field_encryption_key'    =>", 1)
        open(CFG, 'w').write(cfg)
    try:
        open(CFG, 'w').write(cfg.replace("'two_factor_required'     => true", "'two_factor_required'     => false"))
        time.sleep(3.5)   # opcache re-checks a file after 2 WHOLE seconds, so 2.5 could still serve the old one
        k = C(); r = k.login(OWNER, OPW)
        T('kill switch (config false): owner signs in with the password alone', r.status_code == 302 and '/admin/dashboard' in k.loc(r), k.loc(r))
        T('...and has a real session', k.get('/admin/dashboard').status_code == 200)
        r = k.get('/admin/tech-diagnostics')
        T('...and diagnostics says it is OFF', 'Switched off' in r.text, r.status_code)
    finally:
        open(CFG, 'w').write(cfg)
        time.sleep(3.5)
    k = C(); r = k.login(OWNER, OPW)
    T('switch back on: the code step returns', '/admin/2fa' in k.loc(r), (r.status_code, k.loc(r), re.findall(r'class="alert[^"]*"[^>]*>([^<]+)', r.text), sql('SELECT COUNT(*) FROM rate_limit_hits'), sql('SELECT * FROM rate_limit_hits LIMIT 3')))

    r = subprocess.run(['php', 'bin/reset_2fa.php', OWNER], cwd=REPO, capture_output=True, text=True)
    T('CLI reset works', 'Done.' in r.stdout and sql("SELECT COUNT(*) FROM admin_2fa WHERE admin_id=1") == '0', r.stdout + r.stderr)
    r = subprocess.run(['php', 'bin/reset_2fa.php', OWNER], cwd=REPO, capture_output=True, text=True)
    T('CLI reset twice is harmless', 'Nothing to do' in r.stdout)
    r = subprocess.run(['php', 'bin/reset_2fa.php', 'nobody@example.org'], cwd=REPO, capture_output=True, text=True)
    T('CLI reset of an unknown account says so', 'No organizer account' in r.stdout + r.stderr)
    T('CLI audit entry', sql("SELECT COUNT(*) FROM audit_log WHERE action='2fa.reset' AND actor_email='terminal'") == '1')
finally:
    server.terminate()
    print('E2E 2FA:', 'OK' if bad == 0 else 'FAILED', f'({ok} passed, {bad} failed)')
    sys.exit(0 if bad == 0 else 1)
