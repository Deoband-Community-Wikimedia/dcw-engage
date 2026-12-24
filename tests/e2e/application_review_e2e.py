"""
End-to-end check of /admin/application-review: the queue, one application, every action, the scholarship
panels, the CSV and saved filters. Needs the throwaway database from tests/e2e/setup.php.
Set SNAPSHOT=<file> to also write every response (tokens and times masked), to compare two versions of the page.
"""
import os, re, subprocess, sys, time, json, requests

REPO = os.environ.get('REPO', os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
B = 'http://127.0.0.1:8000'
PAGE = '/admin/application-review'

def sql(q):
    r = subprocess.run(['mysql', 'engage', '-N', '-B', '-e', q], capture_output=True, text=True)
    if r.returncode: raise RuntimeError(r.stderr)
    return r.stdout.strip()

ok = bad = 0
shots = []

def T(name, cond, extra=''):
    global ok, bad
    if cond: ok += 1
    else:
        bad += 1
        print('FAIL', name, str(extra)[:300])

def mask(text):
    text = re.sub(r'(name="csrf_token" value=")[^"]+', r'\1X', text)
    text = re.sub(r'nonce="[^"]+"', 'nonce="X"', text)
    text = re.sub(r'\?v=\d+', '?v=X', text)
    text = re.sub(r'/resume/[A-Za-z0-9_-]+', '/resume/X', text)
    text = re.sub(r'\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?', 'WHEN', text)
    text = re.sub(r'\d{1,2} [A-Z][a-z]{2} \d{4}(,)? \d{1,2}:\d{2} ?([AaPp][Mm])?( IST)?', 'WHEN', text)
    text = re.sub(r'\s+', ' ', text)
    return text.replace('> <', '><').strip()

s = requests.Session()

def shot(label, r):
    shots.append({'step': label, 'code': r.status_code, 'to': r.headers.get('Location', ''), 'body': mask(r.text)})
    broke = r'Fatal error|Warning</b>|Notice</b>' + ('' if r.status_code in (403, 404) else r'|Something went wrong</h1>')
    T(label + ': no PHP error', not re.search(broke, r.text), r.text[:200])
    return r

def get(label, path):
    return shot(label, s.get(B + path, allow_redirects=False))

def csrf():
    return re.search(r'name="csrf_token" value="([^"]+)"', s.get(B + PAGE).text).group(1)

def post(label, path, data):
    """Sends a form. A redirect is followed once, so the message on the next page is checked too."""
    r = shot(label, s.post(B + path, data=dict(data, csrf_token=csrf()), allow_redirects=False))
    if r.status_code == 302:
        return get(label + ' (after redirect)', r.headers['Location'])
    return r

def status(app_id):
    return sql(f'SELECT status FROM applications WHERE id={app_id}')

def seed():
    sql("DELETE FROM forms; DELETE FROM admin_review_filters; DELETE FROM rate_limit_hits")
    club = {'name': 'club', 'label': 'Club', 'type': 'select', 'options': ['North', 'South']}
    why = {'name': 'why', 'label': 'Why?', 'type': 'textarea'}
    forms = [(901, 'e2e-program', {'title': 'Program', 'fields': [club, why]}, 1),
             (902, 'e2e-swag', {'title': 'Swag', 'kind': 'swag', 'fields': [why]}, 1),
             (903, 'e2e-scholarship', {'title': 'Scholarship', 'fields': [why]}, 1),
             (904, 'e2e-closed', {'title': 'Closed one', 'fields': [why]}, 0),
             (905, 'e2e-feedback', {'title': 'Feedback', 'kind': 'feedback', 'fields': [why]}, 1)]
    for fid, slug, schema, active in forms:
        sql(f"INSERT INTO forms (id, form_type, schema_json, is_active) VALUES ({fid}, '{slug}', '{json.dumps(schema)}', {active})")

    def app(app_id, form, state, name, day, extra=''):
        data = json.dumps({'club': 'North' if app_id % 2 else 'South', 'why': f'Because <{name}>'})
        sql(f"INSERT INTO applications (id, tracking_id, form_id, email, applicant_name, status, form_data, created_at, updated_at{', letter_failed' if extra else ''}) "
            f"VALUES ({app_id}, 'DCW-{app_id:06d}', {form}, 'a{app_id}@example.org', '{name}', '{state}', '{data}', "
            f"'2026-01-{day:02d} 10:00:00', '2026-01-{day:02d} 10:00:00'{', 1' if extra else ''})")

    for i, state in enumerate(['New', 'New', 'Under Review', 'Draft', 'Accepted', 'Rejected', 'Discarded', 'New', 'New', 'New']):
        app(1001 + i, 901, state, f'Person {i + 1}', 1 + i)
    for i in range(55):   # enough for a second page
        app(1100 + i, 901, 'Accepted', f'Extra {i:02d}', 1 + i % 28)
    app(2001, 902, 'Accepted', 'Swag Courier', 2)
    app(2002, 902, 'Accepted', 'Swag Hand', 3)
    app(3001, 903, 'New', '=Formula Name', 4)
    app(3002, 903, 'New', 'Scholar Two', 5)
    app(3003, 903, 'Accepted', 'Scholar Three', 6)
    app(3004, 903, 'Rejected', 'Scholar Four', 7, extra='unsent')
    app(3005, 903, 'New', 'Scholar Five', 8)

def run():
    tok = re.search(r'name="csrf_token" value="([^"]+)"', s.get(B + '/admin/login').text).group(1)
    r = s.post(B + '/admin/login', data={'csrf_token': tok, 'email': 'org@example.org', 'password': 'OrganizerPass1'}, allow_redirects=False)
    T('organizer signs in', r.status_code == 302, r.status_code)

    # ---- Reading
    r = get('queue', PAGE)
    T('queue lists programs', r.status_code == 200 and 'Person 1' in r.text and 'Swag Courier' in r.text)
    T('feedback form is left out', '/e2e-feedback' not in r.text)
    for q in ['form=e2e-program', 'form=e2e-program&page=2', 'form=e2e-program&status=Rejected', 'status=Discarded',
              'form=e2e-program&answer=club%3DNorth', 'form=e2e-closed', 'form=nope']:
        get('queue ' + q, PAGE + '?' + q)
    for app_id in [1001, 1003, 1004, 1005, 1006, 1007, 2001, 3003, 3004]:
        r = get(f'application {app_id}', f'{PAGE}?id={app_id}')
        T(f'application {app_id} opens', r.status_code == 200 and f'DCW-{app_id:06d}' in r.text, r.status_code)
    T('unknown application is 404', get('unknown', PAGE + '?id=999999').status_code == 404)
    r = s.post(B + PAGE, data={'id': 1001, 'action': 'approve', 'csrf_token': 'bad'}, allow_redirects=False)
    T('bad CSRF is refused', r.status_code == 403 and status(1001) == 'New', r.status_code)

    # ---- One application
    post('unknown action', PAGE + '?id=1001', {'id': 1001, 'action': 'nothing'})
    post('review', PAGE + '?id=1001', {'id': 1001, 'action': 'review', 'note': 'Looking'})
    T('marked under review', status(1001) == 'Under Review')
    post('ask with no message', PAGE + '?id=1001', {'id': 1001, 'action': 'info', 'message': ''})
    r = post('ask for information', PAGE + '?id=1001', {'id': 1001, 'action': 'info', 'message': 'Please send ID'})
    T('sent back, link shown when mail fails', status(1001) == 'Draft' and '/resume/' in r.text)
    r = post('new link', PAGE + '?id=1001', {'id': 1001, 'action': 'resend', 'message': 'Again'})
    T('new link shown when mail fails', '/resume/' in r.text)
    post('approve', PAGE + '?id=1002', {'id': 1002, 'action': 'approve'})
    T('accepted', status(1002) == 'Accepted')
    post('approve twice', PAGE + '?id=1002', {'id': 1002, 'action': 'approve'})
    post('reject', PAGE + '?id=1003', {'id': 1003, 'action': 'reject', 'note': 'Sorry'})
    T('rejected', status(1003) == 'Rejected')
    post('restore', PAGE + '?id=1007', {'id': 1007, 'action': 'restore'})
    T('restored', status(1007) == 'New')
    post('discard', PAGE + '?id=1007', {'id': 1007, 'action': 'discard'})
    T('discarded', status(1007) == 'Discarded')
    post('dispatch without courier', PAGE + '?id=2001', {'id': 2001, 'action': 'dispatch', 'method': 'courier'})
    courier = re.search(r'<select id="dc".*?<option value="([^"]+)"', s.get(f'{B}{PAGE}?id=2001').text, re.S).group(1)
    post('dispatch by courier', PAGE + '?id=2001', {'id': 2001, 'action': 'dispatch', 'method': 'courier', 'courier': courier, 'awb': 'AWB123'})
    post('dispatch by hand', PAGE + '?id=2002', {'id': 2002, 'action': 'dispatch', 'method': 'hand'})
    T('dispatched', status(2001) == 'Dispatched' and status(2002) == 'Dispatched')

    # ---- Bulk
    bulk = lambda label, act, ids, note='': post(label, PAGE, {'action': 'bulk', 'bulk_action': act, 'ids[]': ids, 'note': note})
    bulk('bulk without action', '', [1008])
    bulk('bulk without ids', 'approve', [])
    bulk('bulk info without note', 'info', [1008])
    bulk('bulk over the limit', 'approve', list(range(1100, 1201)))
    bulk('bulk review', 'review', [1008, 1002, 999999])
    bulk('bulk info', 'info', [1009], 'Need more')
    bulk('bulk approve', 'approve', [1008, 1010], 'Welcome')
    T('bulk approved', status(1008) == 'Accepted' and status(1010) == 'Accepted')
    bulk('bulk restore', 'restore', [1007, 1002])

    # ---- Scholarship letters and award confirmation
    letters = {'form_id': 903, 'enabled': '1', 'award_subject': 'Award', 'award_body': 'Well done. [{confirm_link} Confirm your place]',
               'decline_subject': 'Sorry', 'decline_body': 'Not this time.'}
    confirm = {'form_id': 903, 'confirm_enabled': '1', 'confirm_deadline': '2027-06-01T12:00', 'confirm_intro': "Hello '''there'''",
               'confirm_fields': 'City | text | required\nStay? | select | required | Yes, No\nNights | number | optional | | if Stay? = Yes'}
    post('confirm before letters', PAGE + '?form=e2e-scholarship', dict(confirm, action='save_confirm'))
    post('preview award letter', PAGE, dict(letters, action='preview_award'))
    post('preview decline letter', PAGE, dict(letters, action='preview_decline'))
    post('preview confirmation page', PAGE, dict(confirm, action='preview_confirm'))
    post('save letters', PAGE + '?form=e2e-scholarship', dict(letters, action='save_letters'))
    post('letters lose the link later', PAGE, dict(letters, action='save_letters', form_id=999))
    post('save confirmation', PAGE + '?form=e2e-scholarship', dict(confirm, action='save_confirm'))
    T('confirmation is on', sql('SELECT enabled FROM award_confirm_settings WHERE form_id=903') == '1')
    post('letter without link is refused', PAGE, dict(letters, action='save_letters', award_body='No link'))
    post('approve with letter', PAGE + '?id=3001', {'id': 3001, 'action': 'approve'})
    T('accepted on a letter program', status(3001) == 'Accepted')
    post('send letter again', PAGE + '?id=3001', {'id': 3001, 'action': 'resend_letter'})
    post('reminder', PAGE + '?id=3001', {'id': 3001, 'action': 'remind_confirm'})
    post('mark declined', PAGE + '?id=3003', {'id': 3003, 'action': 'mark_declined', 'reason': 'Phoned'})
    bulk('bulk approve with letter', 'approve', [3002])
    bulk('bulk reject with letter', 'reject', [3005])
    bulk('bulk resend letter', 'resend_letter', [3004, 1008])
    bulk('bulk reminder', 'remind_confirm', [3002, 3003, 1008])
    bulk('bulk mark declined', 'mark_declined', [3002, 3003, 1008], 'By email')
    for app_id in [3001, 3002, 3003, 3004]:
        get(f'after letters {app_id}', f'{PAGE}?id={app_id}')
    get('queue with letters', PAGE + '?form=e2e-scholarship')
    r = get('confirmation CSV', PAGE + '?export_confirm=903')
    T('CSV downloads', r.status_code == 200 and 'text/csv' in r.headers.get('Content-Type', '') and "'=Formula Name" in r.text, r.text[:200])
    T('CSV of an unknown program is 404', get('CSV unknown', PAGE + '?export_confirm=999').status_code == 404)

    # ---- Saved filters
    where = PAGE + '?form=e2e-program&status=New'
    post('save filter', where, {'action': 'save_filter', 'filter_name': 'Waiting'})
    filter_id = sql("SELECT id FROM admin_review_filters WHERE name='Waiting'")
    T('filter saved', filter_id != '')
    post('delete filter', where, {'action': 'delete_filter', 'filter_id': filter_id or 0})
    T('filter deleted', sql('SELECT COUNT(*) FROM admin_review_filters') == '0')

    shots.append({'step': 'database', 'body': sql(
        "SELECT id, status, letter_failed FROM applications ORDER BY id; "
        "SELECT application_id, decision, reason, decided_by FROM application_history ORDER BY id; "
        "SELECT action, target, detail FROM audit_log WHERE action NOT LIKE 'admin.%' ORDER BY id")})

srv = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-S', '127.0.0.1:8000', 'index.php'], cwd=REPO,
                       stdout=open('/tmp/review.log', 'w'), stderr=subprocess.STDOUT)
try:
    time.sleep(1.5)
    sql('DELETE FROM audit_log; ALTER TABLE application_history AUTO_INCREMENT = 1')
    seed()
    run()
    log = open('/tmp/review.log').read()
    T('server log has no PHP errors', not re.search(r'PHP (Fatal|Warning|Notice|Deprecated)', log), log[-500:])
finally:
    srv.terminate()
    if os.environ.get('SNAPSHOT'):
        json.dump(shots, open(os.environ['SNAPSHOT'], 'w'), indent=1)
    print('APPLICATION REVIEW E2E:', 'OK' if bad == 0 else 'FAILED', f'({ok} passed, {bad} failed, {len(shots)} steps)')
if bad: sys.exit(1)
