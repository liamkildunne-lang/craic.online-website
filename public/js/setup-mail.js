import { api, showMsg } from './common.js';

const form = document.getElementById('f-mail');
const msg = form.querySelector('.msg');
const btn = form.querySelector('button[type=submit]');

form.querySelector('.show-pw').addEventListener('click', (e) => {
  const input = form.elements.password;
  input.type = input.type === 'password' ? 'text' : 'password';
  e.target.textContent = input.type === 'password' ? 'Show' : 'Hide';
});

api('me').then((d) => {
  if (d.emailReady) {
    form.querySelectorAll('input, button').forEach((el) => { el.disabled = true; });
    showMsg(msg, 'Email is connected.', true);
    const test = document.createElement('button');
    test.type = 'button';
    test.className = 'btn';
    test.textContent = 'Send a test email to support@';
    form.querySelector('.form-actions').append(test);
    test.addEventListener('click', async () => {
      test.disabled = true;
      showMsg(msg, 'Sending...', true);
      try {
        const r = await api('mail-test', { method: 'POST' });
        showMsg(msg, `Sent. Check the ${r.sentTo} inbox in a minute (and its spam folder).`, true);
      } catch (err) {
        showMsg(msg, err.message);
        test.disabled = false;
      }
    });
  }
}).catch(() => {});

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const email = form.elements.email.value.trim();
  const password = form.elements.password.value;
  if (!password) return showMsg(msg, 'Type the mailbox password.');
  btn.disabled = true;
  showMsg(msg, 'Logging in to the mailbox and sending a test email. This can take up to 30 seconds.', true);
  try {
    const r = await api('mail-setup', { method: 'POST', body: { email, password } });
    form.elements.password.value = '';
    form.querySelectorAll('input, button').forEach((el) => { el.disabled = true; });
    showMsg(msg, `Done. Email is connected and a test email is on its way to ${r.sentTo}. Sign-up confirmations and password resets will now come from ${r.from}.`, true);
  } catch (err) {
    btn.disabled = false;
    showMsg(msg, err.message);
  }
});
