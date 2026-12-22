export type Theme = 'light' | 'dark';
const KEY='ai-moodle-theme';
export function initialTheme():Theme {
 try {const saved=localStorage.getItem(KEY);if(saved==='light'||saved==='dark')return saved;}catch{/* Storage may be disabled. */}
 return matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';
}
export function applyTheme(theme:Theme){
 document.documentElement.dataset.theme=theme;
 document.documentElement.style.colorScheme=theme;
 try{localStorage.setItem(KEY,theme);}catch{/* The theme still applies for this session. */}
}
applyTheme(initialTheme());
