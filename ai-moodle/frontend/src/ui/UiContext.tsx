import {createContext, useContext, useMemo, useState} from 'react';
import type {ReactNode} from 'react';
import CoursePicker from './CoursePicker';
import NewCourseSheet from './NewCourseSheet';
import TaskSheet from './TaskSheet';
import type {Task} from '../integration/templates';

interface Ui {
  openTask: (tasks: Task[], topics?: string[]) => void;
  openNewCourse: () => void;
  openPicker: () => void;
  startTour: () => void;
  tourRequest: number;
}
const UiContext = createContext<Ui | undefined>(undefined);

/**
 * Карточки (задача, новый курс, выбор курса) открываются из любого раздела и живут поверх страницы.
 * Выбор курса открывается поверх карточки задачи, поэтому заполненные поля не теряются.
 */
export function UiProvider({children}: {children: ReactNode}) {
  const [task, setTask] = useState<{tasks: Task[]; topics?: string[]; key: number} | null>(null);
  const [newCourse, setNewCourse] = useState(false);
  const [picker, setPicker] = useState(false);
  const [tourRequest, setTourRequest] = useState(0);
  const ui = useMemo(() => ({
    openTask: (tasks: Task[], topics?: string[]) => setTask({tasks, topics, key: Date.now()}),
    openNewCourse: () => { setPicker(false); setNewCourse(true); },
    openPicker: () => setPicker(true),
    startTour: () => setTourRequest(n => n + 1),
  }), []);
  return (
    <UiContext.Provider value={{...ui, tourRequest}}>
      {children}
      {task && <TaskSheet key={task.key} tasks={task.tasks} presetTopics={task.topics} onClose={() => setTask(null)} onPickCourse={() => setPicker(true)}/>}
      {newCourse && <NewCourseSheet onClose={() => setNewCourse(false)}/>}
      {picker && <CoursePicker onClose={() => setPicker(false)} onNew={() => { setPicker(false); setTask(null); setNewCourse(true); }}/>}
    </UiContext.Provider>
  );
}

export function useUi() {
  const ui = useContext(UiContext);
  if (!ui) throw new Error('useUi вне UiProvider');
  return ui;
}
