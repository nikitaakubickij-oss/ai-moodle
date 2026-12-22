"""Test the isolated agenttest draft, revision conflict and schema extraction."""
import runpy, json, io, zipfile, uuid
ns=runpy.run_path(__file__.replace('workflow.py','smoke.py'))
request,cfg,opener=ns['request'],ns['cfg'],ns['opener']
current=json.loads(request(cfg['api']+'&action=draft'))
draft=current or {'id':str(uuid.uuid4()),'discipline':'Проверка интеграции','topics':[],'competencies':[],'updatedAt':'2026-11-09T00:00:00Z'}
result=json.loads(request(cfg['api']+'&action=draft',json.dumps(draft).encode()))
assert result['revision']>(draft.get('revision') or 0)
try:
 request(cfg['api']+'&action=draft',json.dumps(draft).encode())
 raise AssertionError('Stale revision accepted')
except ns['urllib'].error.HTTPError as e: assert e.code==409
print('PASS: server draft persistence and stale revision rejection')
# Only an artificial test document is submitted, with no real user data.
buffer=io.BytesIO()
with zipfile.ZipFile(buffer,'w') as z:
 z.writestr('word/document.xml','''<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Рабочая программа дисциплины «Основы Linux». Кафедра информационных систем. Семестр 2. Форма контроля: зачёт. Тема 1: Управление службами. Лекции 4 часа, практические занятия 8 часов, самостоятельная работа 6 часов. Компетенция ОПК-1: применение средств системного администрирования. Документ составлен для тестирования извлечения структуры рабочей программы, содержит только один тематический раздел.</w:t></w:r></w:p></w:body></w:document>''')
boundary='platform-'+uuid.uuid4().hex
body=(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="test-rpd.docx"\r\nContent-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document\r\n\r\n'.encode()+buffer.getvalue()+f'\r\n--{boundary}--\r\n'.encode())
req=ns['urllib'].request.Request(cfg['api']+'&action=analyse',data=body,headers={'Content-Type':'multipart/form-data; boundary='+boundary})
response=json.loads(opener.open(req,timeout=900).read())
assert not response.get('exception'), response.get('message')
assert response['topics'] and response['sourceFileName']=='test-rpd.docx'
assert response['topics'][0]['lectures']==4 and response['topics'][0]['practice']==8
print('PASS: real DOCX extraction, LLM structured analysis, private source attachment')
