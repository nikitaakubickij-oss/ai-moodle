"""Live integration check. Credentials are read locally and never printed."""
import json, os, re, urllib.request, urllib.parse, http.cookiejar
from pathlib import Path
secrets = Path(os.environ.get('MOODLE_SECRETS','/home/ldrshza/twst-docker/moodle-lab/.secrets.env')).read_text()
match=re.search(r'^\s*(?:export\s+)?MOODLE_PASS_AGENTTEST=(.+)$',secrets,re.M)
assert match, 'No test credential configured'
password=match.group(1).strip().strip('\"\'')
base=os.environ.get('MOODLE_URL','http://localhost:8000')
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def request(path, data=None):
 return opener.open(path if path.startswith('http') else base+path, data=data, timeout=60).read().decode()
login=request('/login/index.php')
token=re.search(r'name="logintoken" value="([^"]+)"',login).group(1)
request('/login/index.php',urllib.parse.urlencode({'username':'agenttest','password':password,'logintoken':token}).encode())
page=request('/local/aiagent/platform.php')
cfg=json.loads(re.search(r'window.LOCAL_AIAGENT=(.*?);</script>',page).group(1))
assert cfg['username'] and cfg['api']
courses=json.loads(request(cfg['api']+'&action=courses'))
assert isinstance(courses['courses'],list)
assert all(c['id']>1 for c in courses['courses'])
history=json.loads(request(cfg['endpoint'], json.dumps({'action':'sessions'}).encode()))
assert 'exception' not in history and 'error' not in history
try:
 bad=json.loads(request(cfg['api'].split('?')[0]+'?action=courses'))
 assert 'exception' in bad or 'error' in bad
except urllib.error.HTTPError as e:
 assert e.code in (400,403)
for asset in re.findall(r'(?:src|href)="([^"]+/platform/assets/[^"]+)"',page):
 assert request(asset)
print('PASS: login, platform bootstrap, assets, permitted courses, agent history, CSRF rejection')
