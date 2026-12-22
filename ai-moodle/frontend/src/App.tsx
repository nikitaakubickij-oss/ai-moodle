import {HashRouter, Navigate, Route, Routes} from 'react-router-dom';
import Shell from './ui/Shell';
import {UiProvider} from './ui/UiContext';
import Workspace from './views/Workspace';
import Courses from './views/Courses';
import Rpd from './views/Rpd';
import HistoryView from './views/HistoryView';
import SettingsView from './views/SettingsView';

export default function App() {
  return (
    <HashRouter>
      <UiProvider>
        <Routes>
          <Route element={<Shell/>}>
            <Route path="/" element={<Workspace/>}/>
            <Route path="/courses" element={<Courses/>}/>
            <Route path="/rpd" element={<Rpd/>}/>
            <Route path="/history" element={<HistoryView/>}/>
            <Route path="/settings" element={<SettingsView/>}/>
            {/* Старые адреса из ссылок и инструкций агента. */}
            <Route path="/generation" element={<Navigate to="/" replace/>}/>
            <Route path="/upload" element={<Navigate to="/rpd" replace/>}/>
            <Route path="/analysis" element={<Navigate to="/rpd" replace/>}/>
            <Route path="/editor" element={<Navigate to="/courses" replace/>}/>
            <Route path="/export" element={<Navigate to="/courses" replace/>}/>
            <Route path="/versions" element={<Navigate to="/history" replace/>}/>
            <Route path="*" element={<Navigate to="/" replace/>}/>
          </Route>
        </Routes>
      </UiProvider>
    </HashRouter>
  );
}
