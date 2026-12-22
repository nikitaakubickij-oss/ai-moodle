import './integration/theme';
import './styles.css';
import {StrictMode} from 'react';
import {createRoot} from 'react-dom/client';
import App from './App.tsx';
import {CourseProvider} from './context/CourseContext.tsx';

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <CourseProvider>
      <App/>
    </CourseProvider>
  </StrictMode>,
);
