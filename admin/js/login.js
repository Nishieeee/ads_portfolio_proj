/**
 * Clein.dev — CMS Login
 * Authenticates against POST /api/auth/login, which establishes the admin session cookie.
 */
document.addEventListener('DOMContentLoaded', () => {
    const API_BASE = (() => {
        const loc = window.location.pathname;
        const adminIdx = loc.indexOf('/admin');
        if (adminIdx !== -1) {
            return loc.substring(0, adminIdx) + '/api';
        }
        return '../api';
    })();

    const form = document.getElementById('loginForm');
    if (!form) return;

    form.addEventListener('submit', async (e) => {
        e.preventDefault();

        const errorBox = document.getElementById('loginError');
        const submitBtn = document.getElementById('loginSubmit');
        errorBox.textContent = '';
        submitBtn.disabled = true;

        try {
            const res = await fetch(`${API_BASE}/auth/login`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    username: document.getElementById('loginUsername').value.trim(),
                    password: document.getElementById('loginPassword').value
                })
            });
            const data = await res.json().catch(() => null);

            if (!res.ok || !data?.success) {
                throw new Error(data?.message || 'Invalid username or password.');
            }

            // Session cookie is set; reload renders the authenticated CMS dashboard.
            window.location.reload();
        } catch (err) {
            errorBox.textContent = err.message || 'Unable to sign in.';
            submitBtn.disabled = false;
        }
    });
});
