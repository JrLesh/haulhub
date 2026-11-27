import { StrictMode, useState } from 'react';
import { createRoot } from 'react-dom/client';
import './design-tokens.css';
import './styles.css';
function App() {
  const [status, setStatus] = useState('Not checked');
  const [busy, setBusy] = useState(false);
  async function checkBackend() {
    if (!import.meta.env.DEV) { setStatus('Use npm run dev for the Laravel health proxy.'); return; }
    setBusy(true); setStatus('Checking…');
    try {
      const response = await fetch('/up', { signal: AbortSignal.timeout(5000), cache: 'no-store' });
      setStatus(response.ok ? 'Health endpoint responded successfully' : `Health endpoint returned HTTP ${response.status}`);
    } catch { setStatus('Backend unavailable. Start Laravel on port 8000.'); }
    finally { setBusy(false); }
  }
  return <><header><img src="/assets/primary-dark.svg" alt="HaulHub"/><span>ENGINEERING FOUNDATION · DEV01</span></header><main><p className="eyebrow">PHASE 03 / FULL-STACK ENGINEERING</p><h1>From prototype<br/>to product<span>.</span></h1><p className="intro">The foundation for a connected digital freight marketplace. This starter is not the integrated production workspace.</p><section className="cards"><article><p className="eyebrow">01 / FRONTEND</p><h2>React workspace</h2><p>When this page renders, the local frontend development server is working.</p></article><article><p className="eyebrow">02 / BACKEND</p><h2>Laravel health</h2><p role="status" aria-live="polite">{status}</p><button disabled={busy} onClick={checkBackend}>{busy?'Checking…':'Check backend'}</button><small>HTTP readiness only; database readiness is verified separately.</small></article><article><p className="eyebrow">03 / DATABASE</p><h2>PostgreSQL 16</h2><p>Configured via Docker Compose. Run the database checks in the setup guide.</p></article></section><p className="note">The previous full interactive prototype is preserved under prototype/preview.html in the repository. No live freight data is collected by this starter.</p></main><footer>Connecting Freight. Moving Business.</footer></>;
}
createRoot(document.getElementById('root')!).render(<StrictMode><App/></StrictMode>);
