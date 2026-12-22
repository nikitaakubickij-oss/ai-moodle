import {test} from 'node:test';
import assert from 'node:assert/strict';
import ts from 'typescript';
import {readFile} from 'node:fs/promises';
let source=await readFile(new URL('../src/integration/templates.ts',import.meta.url),'utf8');
source=source.replace("import {config, prepareAgent} from './api';",'const config=undefined; const prepareAgent=async()=>{};');
const {outputText}=ts.transpileModule(source,{compilerOptions:{module:ts.ModuleKind.ESNext,target:ts.ScriptTarget.ES2022}});
const {buildTaskPrompt}=await import('data:text/javascript;base64,'+Buffer.from(outputText).toString('base64'));
const a={id:'1',name:'Службы Linux',lectures:2,practice:4,selfStudy:2},b={...a,id:'2',name:'Сети TCP/IP'};
const course={discipline:'Linux',department:'ИТ',topics:[a,b],competencies:[],sourceFileName:'rpd.pdf'};
test('only selected topics are sent, including their hours',()=>{
 const prompt=buildTaskPrompt('quiz',course,{topics:[a],amount:15,format:'moodle',notes:'Первый курс'});
 assert.match(prompt,/Службы Linux/);assert.doesNotMatch(prompt,/Сети TCP/);assert.match(prompt,/Количество вопросов: 15/);assert.match(prompt,/практика 4 ч/);assert.match(prompt,/Первый курс/);
});
test('manual topic and Word format override lecture defaults',()=>{
 const prompt=buildTaskPrompt('lecture',course,{topics:[],manualTopic:'Журнал systemd',amount:5,format:'docx',notes:''});
 assert.match(prompt,/Журнал systemd/);assert.match(prompt,/документ DOCX/);assert.doesNotMatch(prompt,/как страницу Moodle/);assert.doesNotMatch(prompt,/Сети TCP/);
});
test('all topics are included only when explicitly supplied',()=>{
 const prompt=buildTaskPrompt('plan',course,{topics:course.topics,amount:1,format:'moodle',notes:''});
 assert.match(prompt,/Службы Linux/);assert.match(prompt,/Сети TCP/);assert.match(prompt,/создание курса после отдельного согласия/);
});
