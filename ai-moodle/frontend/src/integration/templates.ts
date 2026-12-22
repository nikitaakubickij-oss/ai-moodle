import type {CourseIR, CourseTopic} from '../types/course';
import type {Target} from '../context/CourseContext';

export type Task = 'plan' | 'lecture' | 'laboratory' | 'quiz' | 'assignment';

export const TASKS: Record<Task, {title: string; hint: string; amountLabel?: string; amount?: number; max?: number}> = {
  plan: {title: 'План курса', hint: 'Разделы, занятия и контроль по темам'},
  lecture: {title: 'Лекция', hint: 'Страница Moodle или документ Word', amountLabel: 'Страниц', amount: 4, max: 30},
  laboratory: {title: 'Лабораторная работа', hint: 'Документ Word с вариантами', amountLabel: 'Вариантов', amount: 3, max: 30},
  quiz: {title: 'Тест', hint: 'Вопросы с оцениванием в Moodle', amountLabel: 'Вопросов', amount: 10, max: 100},
  assignment: {title: 'Практическое задание', hint: 'Задание Moodle с критериями', amountLabel: 'Академических часов', amount: 2, max: 30},
};

const INSTRUCTIONS: Record<Task, string> = {
  plan: 'Предложи план курса списком по разделам: темы, занятия с часами (лекции, практики, лабораторные) и контроль. После моего согласия внеси его в курс через apply_course_plan. Статьёй план не оформляй, другие материалы пока не создавай.',
  lecture: 'Подготовь лекцию: цели, основные понятия, объяснения, примеры, вопросы для самопроверки и источники. Согласуй план перед написанием.',
  laboratory: 'Подготовь лабораторную работу документом Word: цель, исходные условия, теория, порядок выполнения, варианты, требования к результату, критерии оценки, контрольные вопросы и источники. Согласуй план.',
  quiz: 'Подготовь тест с оцениванием по материалам курса и базе знаний; у вопросов с выбором 4 варианта и один верный.',
  assignment: 'Подготовь практическое задание Moodle: исходные данные, задача, ожидаемый результат, формат сдачи и критерии оценивания.',
};

/** Общие параметры пакета задач. */
/**
 * Формулировки для пакета: без «только план, материалы не создавай» и без согласования каждого материала
 * отдельно. Иначе модель путается: пакет просит создать материалы, а пункт плана запрещает.
 */
const IN_BUNDLE: Record<Task, string> = {
  plan: 'Структура разделов курса (темы, занятия с часами, контроль); после согласия внеси её первым шагом через apply_course_plan, а остальные материалы клади в эти разделы. Статьёй план не оформляй.',
  lecture: 'Лекция: цели, основные понятия, объяснения, примеры, вопросы для самопроверки и источники.',
  laboratory: 'Лабораторная документом Word: цель, исходные условия, теория, порядок выполнения, варианты, требования к результату, критерии оценки, контрольные вопросы.',
  quiz: 'Тест в Moodle по материалам курса; у вопросов с выбором 4 варианта и один верный.',
  assignment: 'Задание Moodle: исходные данные, задача, ожидаемый результат, формат сдачи и критерии оценивания.',
};

export interface TaskOptions {
  topics: CourseTopic[];
  manualTopic: string;
  section: string;
  notes: string;
}
/** Параметры конкретного материала. */
export interface TaskParams { amount: number; format: 'moodle' | 'docx' }

function topicLines(o: TaskOptions): string {
  if (o.manualTopic.trim()) return o.manualTopic.trim();
  return o.topics.map((t, i) => `${i + 1}. ${t.name} (лекции ${t.lectures} ч., практика ${t.practice} ч., самостоятельно ${t.selfStudy} ч.)`).join('\n');
}

function paramLine(task: Task, p: TaskParams): string {
  if (task === 'lecture') return `формат: ${p.format === 'docx' ? 'документ Word' : 'страница в Moodle'}, около ${p.amount} стр.`;
  if (task === 'laboratory') return `вариантов: ${p.amount}, документ Word`;
  if (task === 'quiz') return `вопросов: ${p.amount}`;
  if (task === 'assignment') return `продолжительность ${p.amount} ак. ч.`;
  return '';
}

/**
 * Запрос агенту. Пишется как сообщение преподавателя: агент видит его в чате таким же, как пользователь.
 * Всё, что выбрано в карточке, передаётся явно, чтобы агент не переспрашивал. Несколько материалов
 * уходят одним сообщением: агент согласует общий план и делает их по очереди.
 */
export function buildTaskPrompt(tasks: Task[], target: Target | null, rpd: CourseIR, o: TaskOptions, params: Partial<Record<Task, TaskParams>>): string {
  const lines: string[] = [];
  if (tasks.length === 1) {
    const t = tasks[0];
    const p = params[t];
    lines.push(`${TASKS[t].title}. ${INSTRUCTIONS[t]}`);
    if (p && t !== 'plan') lines.push(paramLine(t, p).replace(/^./, c => c.toUpperCase()) + '.');
  } else {
    lines.push(`Подготовь по одним и тем же темам несколько материалов (${tasks.length}):`);
    tasks.forEach((t, i) => {
      const p = params[t];
      const extra = p && t !== 'plan' ? ` (${paramLine(t, p)})` : '';
      lines.push(`${i + 1}. ${TASKS[t].title}${extra}. ${IN_BUNDLE[t]}`);
    });
    lines.push('Сначала покажи общий план по всем материалам и дождись одного согласия. После него создавай материалы по очереди инструментами, '
      + 'не останавливайся между ними и не спрашивай разрешения на каждый; после каждого дай ссылку.');
  }
  lines.push(target ? `Курс: «${target.name}» (courseid=${target.id}). Новый курс не создавай.` : 'Курс не выбран: сначала предложи выбрать один из моих курсов.');
  if (o.section.trim()) lines.push(`Раздел курса: ${o.section.trim()}.`);
  const topics = topicLines(o);
  if (topics) lines.push(`Темы:\n${topics}`);
  if (rpd.discipline && rpd.topics.length) lines.push(`Дисциплина по РПД: ${rpd.discipline}${rpd.sourceFileName ? ` (файл ${rpd.sourceFileName})` : ''}.`);
  if (o.notes.trim()) lines.push(`Пожелания: ${o.notes.trim()}`);
  lines.push('Не переспрашивай то, что указано здесь. Студентам ничего не открывай.');
  return lines.join('\n');
}

/** Новый курс: по РПД или только по названию. */
export function buildNewCoursePrompt(name: string, category: {id: number; name: string}, rpd: CourseIR | null): string {
  const lines = [`Создай новый скрытый курс «${name}» в категории «${category.name}» (categoryid=${category.id}).`];
  if (rpd && rpd.topics.length) {
    lines.push('Разделы курса возьми из тем РПД, по одному разделу на тему:');
    lines.push(rpd.topics.map((t, i) => `${i + 1}. ${t.name}`).join('\n'));
    lines.push(`Дисциплина: ${rpd.discipline || name}.`);
  } else {
    lines.push('Предложи 5-8 разделов по названию и согласуй их со мной перед созданием.');
  }
  lines.push('После создания дай ссылку на курс. Студентам курс не открывай.');
  return lines.join('\n');
}
