/**
 * pwa.js — Minimal PWA JavaScript (~70 satır)
 * 1. Service worker kayıt
 * 2. Install prompt (Android/Chrome)
 * 3. Install tracking → PHP backend
 * 4. Push notification subscription
 */

(function () {
  'use strict';

  // ── Service Worker Kayıt ──────────────────────
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('/sw.js', { scope: '/' })
        .catch(() => {}); // sessiz hata
    });
  }

  // ── Install Prompt (Android/Chrome) ──────────
  let deferredPrompt = null;
  const installBtn   = document.getElementById('pwa-install-btn');

  window.addEventListener('beforeinstallprompt', e => {
    e.preventDefault();
    deferredPrompt = e;
    if (installBtn) installBtn.style.display = 'flex';
  });

  if (installBtn) {
    installBtn.addEventListener('click', () => {
      if (!deferredPrompt) return;
      deferredPrompt.prompt();
      deferredPrompt.userChoice.then(choice => {
        if (choice.outcome === 'accepted') trackInstall();
        deferredPrompt = null;
        installBtn.style.display = 'none';
      });
    });
  }

  window.addEventListener('appinstalled', () => trackInstall());

  function trackInstall() {
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrf = csrfMeta ? csrfMeta.content : '';
    fetch('/pwa/install-track', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'csrf_token=' + encodeURIComponent(csrf),
    }).catch(() => {});
  }

  // ── Push Subscription ─────────────────────────
  const vapidMeta = document.querySelector('meta[name="vapid-public-key"]');
  if (vapidMeta && 'serviceWorker' in navigator && 'PushManager' in window) {
    navigator.serviceWorker.ready.then(reg => {
      reg.pushManager.getSubscription().then(existing => {
        if (existing) return; // zaten abone

        reg.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array(vapidMeta.content),
        }).then(sub => {
          const csrfMeta = document.querySelector('meta[name="csrf-token"]');
          const csrf = csrfMeta ? csrfMeta.content : '';
          const key  = sub.getKey('p256dh');
          const auth = sub.getKey('auth');
          const body = [
            'csrf_token='  + encodeURIComponent(csrf),
            'endpoint='    + encodeURIComponent(sub.endpoint),
            'p256dh='      + encodeURIComponent(key  ? btoa(String.fromCharCode(...new Uint8Array(key)))  : ''),
            'auth='        + encodeURIComponent(auth ? btoa(String.fromCharCode(...new Uint8Array(auth))) : ''),
          ].join('&');
          fetch('/pwa/subscribe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body,
          }).catch(() => {});
        }).catch(() => {});
      });
    });
  }

  function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - base64String.length % 4) % 4);
    const base64  = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw     = atob(base64);
    return Uint8Array.from([...raw].map(c => c.charCodeAt(0)));
  }
})();
