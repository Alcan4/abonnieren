#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""End-to-end test against a real, disposable Nextcloud.

    python3 tests/E2E/run.py /path/to/nextcloud HTTP_PORT SMTP_PORT

Needs the accounts alice, bob and carol (password Test-pass-12345, with email
addresses), bob set to German, and mail_smtpport set to SMTP_PORT. Starts its own
web server and mail server. NEVER run this on an instance with real data: it
deletes files and moves queued mail around in time.
"""
import base64, email, email.policy, json, os, signal, socketserver, subprocess, sys, threading, time
import urllib.error, urllib.parse, urllib.request

ROOT, HTTP, SMTP = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
BASE = f'http://127.0.0.1:{HTTP}'
PASSWORD = 'Test-pass-12345'
inbox, refuse_mail, failures = [], False, []


class MailHandler(socketserver.StreamRequestHandler):
	def handle(self):
		say = lambda text: self.wfile.write(text.encode() + b'\r\n')
		say('220 test')
		while line := self.rfile.readline():
			command = line.strip().upper()
			if command.startswith(b'EHLO'):
				say('250 test')
			elif command.startswith(b'RCPT') and refuse_mail:
				say('451 try later')
			elif command == b'DATA':
				say('354 go')
				lines = []
				while (part := self.rfile.readline()) != b'.\r\n':
					lines.append(part[1:] if part.startswith(b'..') else part)
				inbox.append(email.message_from_bytes(b''.join(lines), policy=email.policy.default))
				say('250 ok')
			elif command == b'QUIT':
				say('221 bye')
				return
			else:
				say('250 ok')


def http(method, path, user=None, data=None, headers=None):
	request = urllib.request.Request(BASE + path, method=method, data=data, headers=dict(headers or {}))
	if user:
		request.add_header('Authorization', 'Basic ' + base64.b64encode(f'{user}:{PASSWORD}'.encode()).decode())
	try:
		with urllib.request.urlopen(request, timeout=60) as response:
			return response.status, response.read(), response.headers
	except urllib.error.HTTPError as error:
		return error.code, error.read(), error.headers


def ocs(method, path, user, data=None):
	status, body, _ = http(method, f'/ocs/v2.php{path}', user, json.dumps(data).encode() if data is not None else None,
		{'OCS-APIRequest': 'true', 'Accept': 'application/json', 'Content-Type': 'application/json'})
	return status, json.loads(body)['ocs']['data']


def dav(user, path):
	return f'/remote.php/dav/files/{user}/' + urllib.parse.quote(path)


def put(user, path, content=b'hello'):
	status, _, headers = http('PUT', dav(user, path), user, content)
	assert status in (201, 204), (status, path)
	return str(int(headers['OC-FileId'][:-12])) if headers['OC-FileId'] else None


def mkdir(user, path):
	status, _, headers = http('MKCOL', dav(user, path), user)
	assert status == 201, (status, path)
	return str(int(headers['OC-FileId'][:-12]))


def delete(user, path):
	assert http('DELETE', dav(user, path), user)[0] == 204


def share(user, path, share_type, share_with=None, permissions=31):
	status, data = ocs('POST', '/apps/files_sharing/api/v1/shares', user,
		{'path': path, 'shareType': share_type, 'shareWith': share_with, 'permissions': permissions})
	assert status == 200, data
	return data


def rule(user, file_id, **settings):
	status, data = ocs('PUT', f'/apps/watchdog/api/v1/rules/{file_id}', user, settings)
	assert status == 200, data
	return data


def php(code):
	result = subprocess.run(['php', '-r', f'''require "{ROOT}/lib/base.php"; $db = \\OCP\\Server::get(\\OCP\\IDBConnection::class);
		$app = fn (string $class) => \\OCP\\Server::get("OCA\\\\Watchdog\\\\" . $class); {code}'''], capture_output=True, text=True, cwd=ROOT)
	assert result.returncode == 0, result.stdout + result.stderr
	return result.stdout.strip()


def queue():
	return json.loads(php('echo json_encode($db->executeQuery("SELECT * FROM *PREFIX*watchdog_queue ORDER BY id")->fetchAll());'))


def deliver(skip=100):
	"""Lets some time pass, runs the mail job and returns the emails."""
	inbox.clear()
	php(f'''$db->executeStatement("UPDATE *PREFIX*watchdog_queue SET send_at = send_at - {skip}, created_at = created_at - {skip}");
		$app("Service\\\\MailQueue")->send();''')
	return list(inbox)


def forget_repeats():
	php('$db->executeStatement("DELETE FROM *PREFIX*watchdog_recent");')


def notifications(user):
	return ocs('GET', '/apps/notifications/api/v2/notifications', user)[1]


def text(mail):
	return mail.get_body(('plain',)).get_content()


def check(name, condition, detail=''):
	print(('  ok    ' if condition else '  FAIL  ') + name + ('' if condition else f'  {detail!r}'[:600]))
	if not condition:
		failures.append(name)


def test():
	stamp = str(int(time.time()))
	for user in ('bob', 'carol'):
		ocs('DELETE', '/apps/notifications/api/v2/notifications', user)
	top = f'Top {stamp}'
	top_id = mkdir('alice', top)
	team_id = mkdir('alice', f'{top}/Team')
	share('alice', f'/{top}/Team', 0, 'bob')
	rule('bob', team_id, events=['upload', 'change', 'delete', 'download'], recursive=True, notification=True)

	print('Uploads')
	new_ids = [put('alice', f'{top}/Team/{name}') for name in ('a.txt', 'b.txt', 'c <b>&.txt')]
	rows = queue()
	check('three new files are three events, not six', len(rows) == 3 and {int(r['event']) for r in rows} == {1}, rows)
	check('nothing is sent while a burst may continue', deliver(0) == [])
	mails = deliver()
	check('one email for the burst', len(mails) == 1, [m['subject'] for m in mails])
	check('in German, with the count', mails[0]['subject'] == '3 neue Elemente', mails[0]['subject'])
	body = text(mails[0])
	check('path as the subscriber sees it', '/Team/a.txt' in body and top not in body, body)
	check('no unescaped file names in HTML', 'c <b>' not in mails[0].get_body(('html',)).get_content())
	check('unmangled file names in plain text', 'c <b>&.txt' in body, body)
	check('the queue is empty afterwards', queue() == [])
	check('no email about it to the person acting', all('alice' not in m['to'] for m in mails))
	found = [n for n in notifications('bob') if n['app'] == 'watchdog']
	check('notifications name file and person', len(found) == 3 and any('a.txt' in n['subject'] and 'alice' in n['subject'] for n in found), found)
	status, activity = ocs('GET', '/apps/activity/api/v2/activity?limit=50', 'bob')
	check('activity stream', sorted(str(a['object_id']) for a in activity if a['app'] == 'watchdog' and str(a['object_id']) in new_ids) == sorted(new_ids), activity)

	print('Changes')
	put('alice', f'{top}/Team/a.txt', b'change right after creation')
	check('a change right after the upload is not news', queue() == [])
	forget_repeats()
	put('alice', f'{top}/Team/a.txt', b'one')
	put('alice', f'{top}/Team/a.txt', b'two')
	check('repeated changes are reported once', len(queue()) == 1, queue())
	mails = deliver()
	check('single email with the file name', [m['subject'] for m in mails] == ['Datei geändert: a.txt'], [m['subject'] for m in mails])
	check('link to the file', '/f/' in text(mails[0]) and BASE in text(mails[0]), text(mails[0]))
	put('bob', 'Team/own.txt')
	check('own actions are not reported', queue() == [])

	print('Rules above a share')
	rule('alice', top_id, events=['upload'], recursive=True)
	put('bob', 'Team/from-bob.txt')
	mails = deliver()
	check('the owner hears about a subfolder that others use', len(mails) == 1 and 'alice' in mails[0]['to'], mails)
	ocs('DELETE', f'/apps/watchdog/api/v1/rules/{top_id}', 'alice')

	print('Closest rule decides')
	sub_id = mkdir('alice', f'{top}/Team/Sub')
	deep_id = mkdir('alice', f'{top}/Team/Sub/Deep')
	deliver()
	rule('bob', sub_id, events=['delete'], recursive=True)
	put('alice', f'{top}/Team/Sub/x.txt')
	check('an event switched off on a subfolder stays off', queue() == [], queue())
	ocs('DELETE', f'/apps/watchdog/api/v1/rules/{sub_id}', 'bob')
	rule('bob', team_id, skipFolders=['Sub/Deep'], skipExtensions=['.TMP'])
	put('alice', f'{top}/Team/Sub/Deep/x.txt')
	put('alice', f'{top}/Team/x.tmp')
	check('left out folders and file types', queue() == [], queue())
	put('alice', f'{top}/Team/Sub/y.txt')
	check('their siblings still count', len(queue()) == 1, queue())
	deliver()
	rule('bob', team_id, recursive=False)
	put('alice', f'{top}/Team/Sub/z.txt')
	check('not recursive means direct children only', queue() == [], queue())
	saved = rule('bob', team_id, recursive=True)
	check('saving one setting keeps the others', saved['skipFolders'] == ['Sub/Deep'] and saved['notification'], saved)

	print('Deletions')
	forget_repeats()
	for name in ('b.txt', 'Sub/y.txt'):
		delete('alice', f'{top}/Team/{name}')
	mails = deliver()
	check('deletions arrive', sorted(m['subject'] for m in mails) == ['Datei gelöscht: b.txt', 'Datei gelöscht: y.txt'], [m['subject'] for m in mails])
	single_id = put('alice', f'{top}/single.txt')
	share('alice', f'/{top}/single.txt', 0, 'carol', 1)
	rule('carol', single_id, events=['delete', 'download'], notification=True)
	delete('alice', f'{top}/single.txt')
	mails = deliver()
	check('deletion of a file that was shared by itself', [m['subject'] for m in mails] == ['File deleted: single.txt'], [m['subject'] for m in mails])
	check('its notification still has the name', any('single.txt' in n['subject'] for n in notifications('carol')), notifications('carol'))
	put('alice', f'{top}/Team/later.txt')
	deliver()
	delete('alice', f'{top}/Team/later.txt')
	rule('bob', team_id, events=['upload', 'change', 'download'])
	check('no late email once deletions are switched off', deliver() == [] and queue() == [])
	status, rules = ocs('GET', '/apps/watchdog/api/v1/rules', 'carol')
	check('rule of a deleted file is listed without a file', any(r['fileId'] == single_id and r['file'] is None for r in rules), rules)
	ocs('DELETE', f'/apps/watchdog/api/v1/rules/{single_id}', 'carol')
	check('and can be removed', all(r['fileId'] != single_id for r in ocs('GET', '/apps/watchdog/api/v1/rules', 'carol')[1]))

	print('Downloads')
	doc_id = put('alice', f'{top}/Team/doc.txt', b'0123456789')
	deliver()
	forget_repeats()
	rule('bob', team_id, repeatAfter=0)

	def downloads(name, expected, *request, **options):
		status = http(*request, **options)[0]
		rows = [r for r in queue() if int(r['event']) == 8]
		check(name, status < 400 and len(rows) == expected, (status, rows))
		php('$db->executeStatement("DELETE FROM *PREFIX*watchdog_queue");')

	path = f'{top}/Team/doc.txt'
	downloads('files address', 1, 'GET', dav('alice', path), 'alice')
	downloads('old WebDAV address', 1, 'GET', '/remote.php/webdav/' + urllib.parse.quote(path), 'alice')
	downloads('old files address', 1, 'GET', '/remote.php/files/' + urllib.parse.quote(path), 'alice')
	downloads('HEAD is no download', 0, 'HEAD', dav('alice', path), 'alice')
	downloads('start of a range counts', 1, 'GET', dav('alice', path), 'alice', headers={'Range': 'bytes=0-3'})
	downloads('later ranges do not', 0, 'GET', dav('alice', path), 'alice', headers={'Range': 'bytes=4-'})
	downloads('preview is no download', 0, 'GET', f'/index.php/core/preview?fileId={doc_id}&x=64&y=64', 'alice')
	downloads('folder as archive is one event', 1, 'GET', dav('alice', f'{top}/Team') + '?accept=zip', 'alice')
	downloads('selected files are counted one by one', 2, 'GET', dav('alice', f'{top}/Team') + '?accept=zip&files=' + urllib.parse.quote('["doc.txt","a.txt"]'), 'alice')
	status, direct = ocs('POST', '/apps/dav/api/v1/direct', 'alice', {'fileId': int(doc_id)})
	downloads('direct link of someone else', 1, 'GET', urllib.parse.urlparse(direct['url']).path)
	status, direct = ocs('POST', '/apps/dav/api/v1/direct', 'bob', {'fileId': int(doc_id)})
	downloads('own direct link is an own action', 0, 'GET', urllib.parse.urlparse(direct['url']).path)

	print('Public links')
	link = share('alice', f'/{top}/Team', 3, permissions=15)
	token = link['token']
	downloads('public file address', 1, 'GET', f'/public.php/dav/files/{token}/doc.txt')
	downloads('public archive', 1, 'GET', f'/public.php/dav/files/{token}/?accept=zip')
	downloads('public download button', 1, 'GET', f'/index.php/s/{token}/download?path=%2F&files=doc.txt')
	check('public upload works', http('PUT', f'/public.php/dav/files/{token}/visitor.txt', data=b'x', headers={'X-Requested-With': 'XMLHttpRequest'})[0] == 201)
	rows = queue()
	check('public upload is reported', len(rows) == 1 and int(rows[0]['via_link']) == 1, rows)
	check('the link stays secret', token not in json.dumps(rows))
	mails = deliver()
	check('its email says so', len(mails) == 1 and 'über einen öffentlichen Link' in text(mails[0]) and token not in mails[0].as_string(), [text(m) for m in mails])
	status, answer = ocs('POST', '/apps/watchdog/api/v1/share-notifications', 'alice', {'shareId': str(link['id']), 'eventMask': '9'})
	check('subscribing through a share', status == 200 and answer['eventMask'] == 9 and answer['nodeId'] == int(team_id), answer)
	check('not through the share of someone else', ocs('POST', '/apps/watchdog/api/v1/share-notifications', 'bob', {'shareId': str(link['id']), 'eventMask': '9'})[0] == 404)
	ocs('DELETE', f'/apps/watchdog/api/v1/rules/{team_id}', 'alice')

	print('Mail server problems')
	global refuse_mail
	refuse_mail = True
	put('alice', f'{top}/Team/retry.txt')
	check('a failing mail server does not lose mail', deliver() == [] and len(queue()) == 1 and int(queue()[0]['attempts']) == 1, queue())
	refuse_mail = False
	check('no attempt before the waiting time', deliver(0) == [])
	check('delivered later', len(deliver(400)) == 1 and queue() == [])
	put('alice', f'{top}/Team/crash.txt')
	php('$db->executeStatement("UPDATE *PREFIX*watchdog_queue SET lease = \'dead\', lease_until = 1, attempts = 1");')
	check('mail of a crashed worker is recovered', len(deliver()) == 1 and queue() == [])

	print('Schedules')
	rule('bob', team_id, digest='daily', digestAt='08:00', repeatAfter=600)
	put('alice', f'{top}/Team/d1.txt')
	put('alice', f'{top}/Team/d1.txt', b'changed')
	forget_repeats()
	put('alice', f'{top}/Team/d1.txt', b'changed again')
	local = php('echo (new DateTime("@" . $db->executeQuery("SELECT MIN(send_at) FROM *PREFIX*watchdog_queue")->fetchOne()))->setTimezone(new DateTimeZone("Europe/Berlin"))->format("H:i");')
	check('daily summary at 08:00 in the time zone of the account', local == '08:00', local)
	mails = deliver(86400)
	check('one summary for different events', [m['subject'] for m in mails] == ['2 Ereignisse bei Ihren Dateien'], [m['subject'] for m in mails])
	now = php('echo (new DateTime("now", new DateTimeZone("Europe/Berlin")))->format("H:i");')
	later = php('echo (new DateTime("+2 hours", new DateTimeZone("Europe/Berlin")))->format("H:i");')
	rule('bob', team_id, digest='off', quietFrom=now, quietTo=later)
	put('alice', f'{top}/Team/q1.txt')
	check('held during quiet hours', deliver() == [] and len(queue()) == 1, queue())
	check('also when it becomes due too early', deliver(7300) == [] and len(queue()) == 1, queue())
	rule('bob', team_id, quietFrom='', quietTo='')
	check('sent when quiet hours end', len(deliver(7300)) == 1)
	rule('bob', team_id, snoozedUntil=int(time.time()) + 3600)
	put('alice', f'{top}/Team/s1.txt')
	check('silence while paused', queue() == [])
	rule('bob', team_id, snoozedUntil=0)

	print('Access')
	put('alice', f'{top}/Team/secret.txt')
	shares = ocs('GET', f'/apps/files_sharing/api/v1/shares?path=/{urllib.parse.quote(top)}/Team', 'alice')[1]
	before = len([n for n in notifications('bob') if n['app'] == 'watchdog'])
	for entry in shares:
		if entry['share_type'] == 0:
			ocs('DELETE', f"/apps/files_sharing/api/v1/shares/{entry['id']}", 'alice')
	check('no email after access was withdrawn', deliver() == [] and queue() == [])
	names = [n['subject'] for n in notifications('bob') if n['app'] == 'watchdog']
	check('old notifications disappear, except deletions', before > 0 and all('gelöscht' in n for n in names), names)
	put('alice', f'{top}/Team/secret2.txt')
	check('no new events either', queue() == [])
	check('no rules for files of others', ocs('PUT', f'/apps/watchdog/api/v1/rules/{team_id}', 'carol', {'events': ['download']})[0] == 404)
	check('no access without signing in', http('GET', '/ocs/v2.php/apps/watchdog/api/v1/rules', headers={'OCS-APIRequest': 'true'})[0] == 401)
	check('errors are explained in the language of the account', ocs('PUT', f"/apps/watchdog/api/v1/rules/{put('bob', 'mine.txt')}", 'bob', {'events': []})[1]['message'] == 'Wählen Sie mindestens ein Ereignis aus')

	print('Parallel requests')
	par_id = mkdir('alice', f'{top}/Par')
	share('alice', f'/{top}/Par', 0, 'carol')
	rule('carol', par_id, events=['upload', 'change'])
	target = put('alice', f'{top}/Par/one.txt')
	deliver()
	forget_repeats()
	won = subprocess.run(' & '.join([f'''php -r 'require "{ROOT}/lib/base.php"; echo \\OCP\\Server::get(OCA\\Watchdog\\Service\\RepeatGuard::class)->claim("{stamp}", 60) ? "1" : "0";' '''] * 8) + ' & wait', shell=True, capture_output=True, text=True, cwd=ROOT).stdout
	check('one of eight simultaneous claims wins', sorted(won) == list('00000001'), won)
	for number in range(6):
		put('alice', f'{top}/Par/p{number}.txt')
	inbox.clear()
	php('$db->executeStatement("UPDATE *PREFIX*watchdog_queue SET send_at = 1, created_at = 1");')
	subprocess.run(' & '.join([f'''php -r 'require "{ROOT}/lib/base.php"; \\OCP\\Server::get(OCA\\Watchdog\\Service\\MailQueue::class)->send();' '''] * 4) + ' & wait', shell=True, cwd=ROOT)
	listed = ''.join(text(m) for m in inbox)
	check('four workers send each item exactly once', all(listed.count(f'/p{n}.txt') == 1 for n in range(6)) and queue() == [], listed)


server = socketserver.ThreadingTCPServer(('127.0.0.1', SMTP), MailHandler, bind_and_activate=False)
server.allow_reuse_address = server.daemon_threads = True
server.server_bind()
server.server_activate()
threading.Thread(target=server.serve_forever, daemon=True).start()
web = subprocess.Popen(['php', '-S', f'127.0.0.1:{HTTP}', '-t', ROOT], env={**os.environ, 'PHP_CLI_SERVER_WORKERS': '4'},
	stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
try:
	for _ in range(50):
		try:
			http('GET', '/status.php')
			break
		except OSError:
			time.sleep(0.1)
	php('foreach (["queue", "rules", "recent"] as $t) { $db->executeStatement("DELETE FROM *PREFIX*watchdog_$t"); }')
	test()
finally:
	os.killpg(web.pid, signal.SIGTERM)
print(f'\n{len(failures)} failed' if failures else '\nAll passed')
sys.exit(1 if failures else 0)
