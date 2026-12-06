import {StrictMode} from 'react';
import {createRoot} from 'react-dom/client';
import LiveApp from './live/LiveApp';
import './design-tokens.css';import './styles.css';import './live/live.css';
createRoot(document.getElementById('root')!).render(<StrictMode><LiveApp/></StrictMode>);
