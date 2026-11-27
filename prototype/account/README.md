# HaulHub 2.0 — Authentication & Onboarding v1.0 (HH-UI04)

Interactive **frontend prototype only**. No server, real accounts, email, identity verification, MFA, file uploads or authentication. Use fictional details. No application persistence or transmission; browser autofill behaviour is outside this prototype's control.

## Open
1. Extract the entire ZIP. Open the extracted directory in VS Code.
2. Open `preview.html` in your browser for a self-contained account experience. No npm install needed.
3. To explore the website and account links, open `website/index.html` with VS Code Live Server or a local static server, or open `index.html` for the account UI. The standalone preview intentionally omits the external website link.
4. If Python is installed, from the project folder run `python -m http.server 8000 --bind 127.0.0.1` and browse to `http://127.0.0.1:8000/website/`. Stop with Ctrl+C. Do not deploy this mock as real authentication.

## Try the workflows
- Sign in: `demo@example.com`, fictional password `ExampleOnly123`. Any syntactically valid email and 12-character demo password can reach the placeholder; this is not credential verification. Select the MFA checkbox to simulate a challenge; code `624913`.
- Registration: fictitious names, email and matching password; acknowledge demo, enter `482731`, select shipper or carrier, enter example business details. For carrier, select vehicle and fleet, attach all three sample controls and acknowledge; the final screen is pending, not approved.
- Recovery: select Forgot password, enter any fictional email, enter `731842` and matching fictional passwords. No password changes.
- Invitation: `DEMO-DRIVER` demonstrates the handoff without assigning a role.
- Reset demo clears in-memory progress. Browser refresh also resets the workflow. Personal/company fields are discarded on screen transitions; returning to a prior form requires re-entry.

## Source
`src/auth.js` renders 14 screen states and handles local validation. `src/auth.css` and the existing `src/design-tokens.*` define the interface. `assets/` contains the established brand imagery. `website/` contains the previous public website with a sign-in/register link; all assets are bundled. `preview.html` embeds styles, script and assets for offline inspection. Screenshots and QA notes are in `docs/`.

## Next integration (SRS HH-F01–03, HH-N02)
Replace all mock code and client-side flows with Laravel APIs and React/TypeScript views. Never use demo codes or accept any password as valid in production. Use secure password hashing, rate limiting, single-use expiring server-side email/reset tokens, session rotation, CSRF, secure cookies, server-issued invitations and organisation-scoped policies. Privileged roles require MFA; carrier bidding and award eligibility must be checked server-side. Store actual documents privately with quarantine/scanning, type/size validation, expiry, reviewer and audit records. Establish privacy notices, retention and carrier evidence policy before collection. No provider selected. See `docs/INTEGRATION.md`.
