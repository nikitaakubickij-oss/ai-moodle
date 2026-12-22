import {test} from 'node:test';
import assert from 'node:assert/strict';
import ts from 'typescript';
import {readFile} from 'node:fs/promises';
const source=await readFile(new URL('../src/integration/api.ts',import.meta.url),'utf8');
const {outputText}=ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.ESNext,target:ts.ScriptTarget.ES2022}});
globalThis.window={LOCAL_AIAGENT:{api:'https://example.test/api?sesskey=test'}};
const {api}=await import('data:text/javascript;base64,'+Buffer.from(outputText).toString('base64'));
test('new user has no draft: null is a valid response',async()=>{
 globalThis.fetch=async()=>new Response('null',{status:200});
 assert.equal(await api('draft'),null);
});
test('saved draft is returned unchanged',async()=>{
 const draft={id:'test',topics:[],competencies:[],revision:1};
 globalThis.fetch=async()=>new Response(JSON.stringify(draft),{status:200});
 assert.deepEqual(await api('draft'),draft);
});
test('Moodle error is still reported',async()=>{
 globalThis.fetch=async()=>new Response(JSON.stringify({exception:'invalid_parameter_exception',message:'Ошибка данных'}),{status:200});
 await assert.rejects(api('draft'),/Ошибка данных/);
});
test('conflict returns the actual server explanation',async()=>{
 globalThis.fetch=async()=>new Response(JSON.stringify({error:'Черновик изменён в другой вкладке'}),{status:409});
 await assert.rejects(api('draft',{}),/Черновик изменён в другой вкладке/);
});
test('handoff passes both task and original file to the agent bridge',async()=>{
 const {prepareAgent}=await import('data:text/javascript;base64,'+Buffer.from(outputText).toString('base64'));
 const file=new File(['test'],'rpd.docx');let received;
 window.LOCAL_AIAGENT_BRIDGE={prepare:async(...args)=>{received=args}};
 await prepareAgent('Проанализируй РПД',file);
 assert.deepEqual(received,['Проанализируй РПД',file]);
});
