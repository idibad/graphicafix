/**
 * Graphicafix Web Push Notification Client & Per-Feature Settings UI
 * Supports Android Chrome/Edge PWAs, iOS 16.4+ Home Screen PWAs, and Desktop browsers.
 * Loaded strictly for internal team/admin users.
 */
(function () {
  if (typeof window === 'undefined' || !window.GFX_PUSH_ELIGIBLE) return;

  const PROMPT_DISMISS_KEY = 'gfx_push_prompt_dismissed_at';
  const DEVICE_OPT_OUT_KEY = 'gfx_push_device_opted_out';
  const DISMISS_DAYS = 7;

  const state = {
    loaded: false,
    vapidPublicKey: '',
    preferences: {},
    categories: {},
    devices: [],
    currentEndpoint: '',
    currentEndpointHash: '',
    isSubscribed: false,
    busy: false,
  };

  function isIOS() {
    return (
      /iPad|iPhone|iPod/.test(navigator.userAgent) ||
      (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
    );
  }

  function isStandalone() {
    return (
      (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) ||
      window.navigator.standalone === true
    );
  }

  function supportsPush() {
    return (
      'serviceWorker' in navigator &&
      'PushManager' in window &&
      'Notification' in window
    );
  }

  function resolveApiUrl(action) {
    const base = (window.GFX_ADMIN_BASE || './').replace(/\/?$/, '/');
    return base + 'push_api.php?action=' + encodeURIComponent(action);
  }

  function resolveSwUrl() {
    const rootBase = (window.GFX_PWA_BASE || '../').replace(/\/?$/, '/');
    return { url: rootBase + 'sw.js', scope: rootBase };
  }

  function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const rawData = window.atob(base64);
    const outputArray = new Uint8Array(rawData.length);
    for (let i = 0; i < rawData.length; i++) {
      outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
  }

  async function sha256Hex(str) {
    if (!window.crypto || !window.crypto.subtle || !str) return '';
    try {
      const buf = new TextEncoder().encode(str);
      const hashBuf = await window.crypto.subtle.digest('SHA-256', buf);
      return Array.from(new Uint8Array(hashBuf))
        .map((b) => b.toString(16).padStart(2, '0'))
        .join('');
    } catch (e) {
      return '';
    }
  }

  async function getRegistration() {
    if (!('serviceWorker' in navigator)) return null;
    try {
      const existing = await navigator.serviceWorker.getRegistration();
      if (existing) return existing;
      const sw = resolveSwUrl();
      return await navigator.serviceWorker.register(sw.url, { scope: sw.scope });
    } catch (e) {
      return await navigator.serviceWorker.ready.catch(() => null);
    }
  }

  async function apiGet(action) {
    const res = await fetch(resolveApiUrl(action), {
      method: 'GET',
      credentials: 'include',
      headers: { Accept: 'application/json' },
    });
    return await res.json();
  }

  async function apiPost(action, body) {
    const res = await fetch(resolveApiUrl(action), {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body || {}),
    });
    return await res.json();
  }

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function showStatusToast(msg, type) {
    let toast = document.getElementById('gfxPushToast');
    if (!toast) {
      toast = document.createElement('div');
      toast.id = 'gfxPushToast';
      toast.style.cssText =
        'position:fixed;bottom:22px;right:22px;z-index:10120;padding:11px 16px;border-radius:12px;' +
        'font-size:13px;font-weight:600;color:#fff;box-shadow:0 10px 28px rgba(15,23,42,0.22);' +
        'max-width:340px;transition:opacity 0.2s,transform 0.2s;opacity:0;transform:translateY(8px);';
      document.body.appendChild(toast);
    }
    toast.style.background =
      type === 'error' ? '#dc2626' : type === 'warning' ? '#d97706' : '#024442';
    toast.textContent = msg;
    requestAnimationFrame(() => {
      toast.style.opacity = '1';
      toast.style.transform = 'translateY(0)';
    });
    clearTimeout(toast._t);
    toast._t = setTimeout(() => {
      toast.style.opacity = '0';
      toast.style.transform = 'translateY(8px)';
    }, 3400);
  }

  function updateIndicators() {
    document.querySelectorAll('[data-push-status-dot]').forEach((el) => {
      if (state.isSubscribed && state.preferences.enabled !== 0) {
        el.style.background = '#10b981';
        el.title = 'Push notifications active on this device';
      } else {
        el.style.background = '#94a3b8';
        el.title = 'Push notifications not enabled on this device';
      }
    });
    document.querySelectorAll('[data-push-status-text]').forEach((el) => {
      if (state.isSubscribed && state.preferences.enabled !== 0) {
        el.textContent = 'Enabled on this device';
        el.style.color = '#059669';
      } else if (state.isSubscribed && state.preferences.enabled === 0) {
        el.textContent = 'Paused (all muted)';
        el.style.color = '#d97706';
      } else if (isIOS() && !isStandalone()) {
        el.textContent = 'Add to Home Screen first';
        el.style.color = '#64748b';
      } else {
        el.textContent = 'Not enabled yet';
        el.style.color = '#64748b';
      }
    });
  }

  async function refreshState() {
    try {
      const data = await apiGet('state');
      if (!data || !data.ok) return false;
      state.loaded = true;
      state.vapidPublicKey = data.vapid_public_key || '';
      state.preferences = data.preferences || {};
      state.categories = data.categories || {};
      state.devices = Array.isArray(data.devices) ? data.devices : [];

      if (supportsPush()) {
        const reg = await getRegistration();
        if (reg && reg.pushManager) {
          const sub = await reg.pushManager.getSubscription();
          if (sub) {
            state.currentEndpoint = sub.endpoint;
            state.currentEndpointHash = await sha256Hex(sub.endpoint);
            state.isSubscribed = true;

            // Silently sync if this device's subscription isn't registered under current user yet
            const existsInList = state.devices.some(
              (d) => d.endpoint_hash === state.currentEndpointHash
            );
            if (!existsInList && Notification.permission === 'granted') {
              const syncRes = await apiPost('subscribe', {
                subscription: sub.toJSON(),
                is_standalone: isStandalone(),
              });
              if (syncRes && syncRes.ok) {
                state.devices = syncRes.devices || state.devices;
                state.preferences = syncRes.preferences || state.preferences;
              }
            }
          } else {
            state.currentEndpoint = '';
            state.currentEndpointHash = '';
            state.isSubscribed = false;

            // If permission was previously granted and user didn't explicitly turn it off, silently re-subscribe
            const optedOut = localStorage.getItem(DEVICE_OPT_OUT_KEY) === '1';
            if (
              Notification.permission === 'granted' &&
              !optedOut &&
              state.vapidPublicKey
            ) {
              await subscribeCurrentDevice(true);
            }
          }
        }
      }

      updateIndicators();
      return true;
    } catch (e) {
      return false;
    }
  }

  async function subscribeCurrentDevice(silent) {
    if (!supportsPush()) {
      if (!silent) {
        showStatusToast(
          isIOS() && !isStandalone()
            ? 'Install Graphicafix to your iOS Home Screen first.'
            : 'This browser does not support Web Push notifications.',
          'warning'
        );
      }
      return false;
    }

    if (!state.vapidPublicKey) {
      await refreshState();
      if (!state.vapidPublicKey) {
        if (!silent) showStatusToast('Push configuration unavailable.', 'error');
        return false;
      }
    }

    try {
      let permission = Notification.permission;
      if (permission === 'default') {
        if (silent) return false;
        permission = await Notification.requestPermission();
      }
      if (permission !== 'granted') {
        if (!silent) {
          showStatusToast(
            'Notification permission was blocked. Please allow notifications in your browser/app settings.',
            'warning'
          );
        }
        renderModalBody();
        return false;
      }

      const reg = await getRegistration();
      if (!reg || !reg.pushManager) {
        if (!silent) showStatusToast('Service Worker is not ready yet. Please refresh and try again.', 'error');
        return false;
      }

      // Wait until SW is active
      if (!reg.active) {
        await navigator.serviceWorker.ready;
      }

      let sub = await reg.pushManager.getSubscription();
      if (!sub) {
        sub = await reg.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array(state.vapidPublicKey),
        });
      }

      const res = await apiPost('subscribe', {
        subscription: sub.toJSON(),
        is_standalone: isStandalone(),
      });

      if (res && res.ok) {
        localStorage.removeItem(DEVICE_OPT_OUT_KEY);
        state.currentEndpoint = sub.endpoint;
        state.currentEndpointHash = await sha256Hex(sub.endpoint);
        state.isSubscribed = true;
        state.devices = res.devices || state.devices;
        state.preferences = res.preferences || state.preferences;
        removeOptInBanner();
        updateIndicators();
        renderModalBody();
        if (!silent) showStatusToast('Push notifications enabled on this device!', 'success');
        return true;
      } else {
        if (!silent) showStatusToast((res && res.message) || 'Could not save push subscription.', 'error');
        return false;
      }
    } catch (err) {
      console.warn('[GfxPush] subscribe error:', err);
      if (!silent) {
        showStatusToast(
          'Could not subscribe this device: ' + (err && err.message ? err.message : 'Unknown error'),
          'error'
        );
      }
      return false;
    }
  }

  async function unsubscribeCurrentDevice(silent) {
    try {
      let endpoint = state.currentEndpoint;
      if (supportsPush()) {
        const reg = await getRegistration();
        if (reg && reg.pushManager) {
          const sub = await reg.pushManager.getSubscription();
          if (sub) {
            endpoint = sub.endpoint;
            await sub.unsubscribe().catch(() => {});
          }
        }
      }
      if (endpoint) {
        const res = await apiPost('unsubscribe', { endpoint });
        if (res && res.ok && Array.isArray(res.devices)) {
          state.devices = res.devices;
        }
      }
      if (!silent) {
        localStorage.setItem(DEVICE_OPT_OUT_KEY, '1');
      }
      state.currentEndpoint = '';
      state.currentEndpointHash = '';
      state.isSubscribed = false;
      updateIndicators();
      renderModalBody();
      if (!silent) showStatusToast('Push notifications disabled on this device.', 'success');
      return true;
    } catch (err) {
      if (!silent) showStatusToast('Failed to unsubscribe device.', 'error');
      return false;
    }
  }

  async function togglePreference(key, checked) {
    const prev = state.preferences[key];
    state.preferences[key] = checked ? 1 : 0;
    updateIndicators();
    renderModalBody();

    try {
      const payload = {};
      payload[key] = checked ? 1 : 0;
      const res = await apiPost('save_preferences', { preferences: payload });
      if (res && res.ok) {
        state.preferences = res.preferences || state.preferences;
        updateIndicators();
      } else {
        state.preferences[key] = prev;
        renderModalBody();
        showStatusToast((res && res.message) || 'Failed to save preference.', 'error');
      }
    } catch (e) {
      state.preferences[key] = prev;
      renderModalBody();
      showStatusToast('Network error while saving preference.', 'error');
    }
  }

  async function sendTestNotification() {
    if (state.busy) return;
    state.busy = true;
    renderModalBody();
    try {
      const res = await apiPost('test_push', {});
      if (res && res.ok) {
        showStatusToast(res.message || 'Test push sent!', 'success');
      } else {
        showStatusToast((res && res.message) || 'Test push failed.', 'warning');
      }
      if (res && Array.isArray(res.devices)) {
        state.devices = res.devices;
      }
    } catch (e) {
      showStatusToast('Network error while sending test push.', 'error');
    } finally {
      state.busy = false;
      renderModalBody();
    }
  }

  async function removeDevice(id, isCurrent) {
    if (isCurrent) {
      await unsubscribeCurrentDevice(false);
      return;
    }
    try {
      const res = await apiPost('remove_device', { id });
      if (res && res.ok) {
        state.devices = res.devices || [];
        renderModalBody();
        showStatusToast('Device removed.', 'success');
      }
    } catch (e) {
      showStatusToast('Could not remove device.', 'error');
    }
  }

  // ── Settings Modal UI ────────────────────────────────────────────────────────
  function injectModalStyles() {
    if (document.getElementById('gfxPushModalStyles')) return;
    const style = document.createElement('style');
    style.id = 'gfxPushModalStyles';
    style.textContent = `
      .gfx-push-overlay {
        position: fixed; inset: 0; background: rgba(15, 23, 42, 0.52);
        backdrop-filter: blur(3px); z-index: 10090; display: none;
        align-items: center; justify-content: center; padding: 14px;
      }
      .gfx-push-overlay.open { display: flex; }
      .gfx-push-modal {
        background: #ffffff; width: 100%; max-width: 520px; max-height: 90vh;
        border-radius: 18px; overflow: hidden; display: flex; flex-direction: column;
        box-shadow: 0 24px 60px rgba(15, 23, 42, 0.25); font-family: inherit;
      }
      .gfx-push-header {
        background: linear-gradient(135deg, #024442 0%, #035e5b 100%);
        color: #fff; padding: 18px 20px; display: flex; align-items: center;
        justify-content: space-between; gap: 12px;
      }
      .gfx-push-header h4 {
        margin: 0; font-size: 16.5px; font-weight: 700; display: flex; align-items: center; gap: 9px;
      }
      .gfx-push-header p {
        margin: 3px 0 0; font-size: 12px; color: rgba(255,255,255,0.82);
      }
      .gfx-push-close {
        background: rgba(255,255,255,0.14); border: none; color: #fff;
        width: 32px; height: 32px; border-radius: 999px; font-size: 18px;
        line-height: 1; cursor: pointer; display: inline-flex; align-items: center; justify-content: center;
      }
      .gfx-push-close:hover { background: rgba(255,255,255,0.25); }
      .gfx-push-body {
        padding: 18px 20px 22px; overflow-y: auto; display: flex; flex-direction: column; gap: 16px;
      }
      .gfx-push-device-box {
        background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; padding: 14px 16px;
      }
      .gfx-push-device-top {
        display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
      }
      .gfx-push-btn {
        border: none; border-radius: 10px; padding: 8px 14px; font-size: 12.5px;
        font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 7px;
        transition: opacity 0.15s, transform 0.1s;
      }
      .gfx-push-btn:disabled { opacity: 0.55; cursor: not-allowed; }
      .gfx-push-btn-primary { background: #024442; color: #fff; }
      .gfx-push-btn-primary:hover:not(:disabled) { opacity: 0.92; }
      .gfx-push-btn-lime { background: #b8f35a; color: #142600; border: 1px solid #a3e635; }
      .gfx-push-btn-outline { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
      .gfx-push-btn-danger { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
      .gfx-push-ios-guide {
        background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px;
        padding: 13px 14px; font-size: 12.5px; color: #78350f; line-height: 1.5;
      }
      .gfx-push-section-title {
        font-size: 11.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.6px;
        color: #64748b; margin: 0 0 8px;
      }
      .gfx-push-toggle-list {
        display: flex; flex-direction: column; gap: 8px;
      }
      .gfx-push-toggle-row {
        display: flex; align-items: center; justify-content: space-between; gap: 12px;
        padding: 11px 13px; border: 1px solid #e2e8f0; border-radius: 12px; background: #fff;
        transition: border-color 0.15s, background 0.15s;
      }
      .gfx-push-toggle-row.muted { opacity: 0.55; background: #f8fafc; }
      .gfx-push-toggle-meta { display: flex; align-items: center; gap: 11px; min-width: 0; }
      .gfx-push-cat-icon {
        width: 34px; height: 34px; border-radius: 10px; flex-shrink: 0;
        display: inline-flex; align-items: center; justify-content: center; font-size: 14px;
      }
      .gfx-push-cat-title { font-size: 13.5px; font-weight: 700; color: #0f172a; line-height: 1.25; }
      .gfx-push-cat-desc { font-size: 11.5px; color: #64748b; line-height: 1.3; margin-top: 2px; }
      .gfx-switch {
        position: relative; display: inline-block; width: 42px; height: 24px; flex-shrink: 0;
      }
      .gfx-switch input { opacity: 0; width: 0; height: 0; }
      .gfx-switch-slider {
        position: absolute; cursor: pointer; inset: 0; background: #cbd5e1;
        border-radius: 999px; transition: 0.2s;
      }
      .gfx-switch-slider:before {
        position: absolute; content: ""; height: 18px; width: 18px; left: 3px; bottom: 3px;
        background: #fff; border-radius: 50%; transition: 0.2s; box-shadow: 0 1px 3px rgba(0,0,0,0.2);
      }
      .gfx-switch input:checked + .gfx-switch-slider { background: #024442; }
      .gfx-switch input:checked + .gfx-switch-slider:before { transform: translateX(18px); }
      .gfx-push-device-item {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        padding: 9px 12px; border-radius: 10px; background: #f8fafc; border: 1px solid #e2e8f0;
        font-size: 12.5px;
      }
      .gfx-push-pill {
        display: inline-block; font-size: 10px; font-weight: 700; padding: 2px 7px;
        border-radius: 999px; background: #dcfce7; color: #166534; margin-left: 6px;
      }
    `;
    document.head.appendChild(style);
  }

  function ensureModalElement() {
    injectModalStyles();
    let overlay = document.getElementById('gfxPushSettingsOverlay');
    if (overlay) return overlay;

    overlay = document.createElement('div');
    overlay.id = 'gfxPushSettingsOverlay';
    overlay.className = 'gfx-push-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.innerHTML = `
      <div class="gfx-push-modal">
        <div class="gfx-push-header">
          <div>
            <h4><i class="fas fa-bell"></i> Push Notification Settings</h4>
            <p>Android, iOS Home Screen App &amp; Desktop alerts</p>
          </div>
          <button type="button" class="gfx-push-close" id="gfxPushModalCloseBtn" aria-label="Close">&times;</button>
        </div>
        <div class="gfx-push-body" id="gfxPushModalBody">
          <div style="text-align:center;padding:28px;color:#64748b;font-size:13px;">Loading push settings...</div>
        </div>
      </div>
    `;
    document.body.appendChild(overlay);

    overlay.addEventListener('click', (e) => {
      if (e.target === overlay) closeSettings();
    });
    document.getElementById('gfxPushModalCloseBtn').addEventListener('click', closeSettings);
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && overlay.classList.contains('open')) closeSettings();
    });
    return overlay;
  }

  function renderModalBody() {
    const bodyEl = document.getElementById('gfxPushModalBody');
    if (!bodyEl) return;

    const iosNeedsInstall = isIOS() && !isStandalone();
    const supported = supportsPush();
    const perm = typeof Notification !== 'undefined' ? Notification.permission : 'unsupported';
    const masterEnabled = state.preferences.enabled !== 0;

    let deviceHtml = '';
    if (iosNeedsInstall) {
      deviceHtml = `
        <div class="gfx-push-ios-guide">
          <div style="font-weight:800;margin-bottom:5px;"><i class="fab fa-apple"></i> iPhone / iPad Setup Required</div>
          Apple requires Graphicafix to be installed to your Home Screen before enabling Push Notifications:
          <ol style="margin:6px 0 0 18px;padding:0;">
            <li>Tap the <strong>Share</strong> icon in Safari at the bottom of your screen.</li>
            <li>Scroll down and tap <strong>Add to Home Screen</strong>.</li>
            <li>Open the <strong>Graphicafix</strong> app icon from your Home Screen and tap <strong>Enable</strong> here.</li>
          </ol>
        </div>
      `;
    } else if (!supported) {
      deviceHtml = `
        <div class="gfx-push-ios-guide" style="background:#fef2f2;border-color:#fecaca;color:#991b1b;">
          <strong>Browser Not Supported</strong><br>
          Web Push is not supported in this browser context. Make sure you are on HTTPS and using Chrome, Edge, Safari (iOS 16.4+ Home Screen app), or Firefox.
        </div>
      `;
    } else if (perm === 'denied') {
      deviceHtml = `
        <div class="gfx-push-ios-guide" style="background:#fef2f2;border-color:#fecaca;color:#991b1b;">
          <strong>Notifications Blocked on This Device</strong><br>
          You previously blocked notifications for Graphicafix. Re-enable them in your browser site settings (or iOS Settings &rarr; Notifications &rarr; Graphicafix), then reload.
        </div>
      `;
    } else {
      deviceHtml = `
        <div class="gfx-push-device-box">
          <div class="gfx-push-device-top">
            <div>
              <div style="font-size:13.5px;font-weight:800;color:#0f172a;">
                ${state.isSubscribed ? '<i class="fas fa-check-circle" style="color:#10b981;"></i> This Device is Subscribed' : '<i class="fas fa-mobile-alt" style="color:#024442;"></i> Enable on This Device'}
              </div>
              <div style="font-size:11.5px;color:#64748b;margin-top:2px;">
                ${state.isSubscribed ? 'Receives alerts even when the app is closed.' : 'Get instant alerts for chat, tasks, notices &amp; DPRs.'}
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              ${
                state.isSubscribed
                  ? `<button type="button" class="gfx-push-btn gfx-push-btn-outline" id="gfxPushTestBtn" ${state.busy ? 'disabled' : ''}><i class="fas fa-paper-plane"></i> Test</button>
                     <button type="button" class="gfx-push-btn gfx-push-btn-danger" id="gfxPushDisableBtn"><i class="fas fa-bell-slash"></i> Turn Off</button>`
                  : `<button type="button" class="gfx-push-btn gfx-push-btn-lime" id="gfxPushEnableBtn"><i class="fas fa-bell"></i> Enable Push</button>`
              }
            </div>
          </div>
        </div>
      `;
    }

    // Master toggle + Per-feature toggles
    let catsHtml = `
      <div>
        <div class="gfx-push-section-title">Feature Notification Toggles</div>
        <div class="gfx-push-toggle-list">
          <div class="gfx-push-toggle-row" style="background:#f0fdfa;border-color:#99f6e4;">
            <div class="gfx-push-toggle-meta">
              <div class="gfx-push-cat-icon" style="background:#024442;color:#fff;"><i class="fas fa-power-off"></i></div>
              <div>
                <div class="gfx-push-cat-title">Master Push Notifications</div>
                <div class="gfx-push-cat-desc">Turn off to temporarily mute all push alerts across your devices</div>
              </div>
            </div>
            <label class="gfx-switch">
              <input type="checkbox" data-pref-key="enabled" ${masterEnabled ? 'checked' : ''}>
              <span class="gfx-switch-slider"></span>
            </label>
          </div>
    `;

    Object.keys(state.categories || {}).forEach((key) => {
      const cat = state.categories[key];
      const isOn = state.preferences[key] !== 0;
      const bg = (cat.color || '#024442') + '18';
      catsHtml += `
        <div class="gfx-push-toggle-row ${!masterEnabled ? 'muted' : ''}">
          <div class="gfx-push-toggle-meta">
            <div class="gfx-push-cat-icon" style="background:${bg};color:${escapeHtml(cat.color || '#024442')};">
              <i class="${escapeHtml(cat.icon || 'fas fa-bell')}"></i>
            </div>
            <div style="min-width:0;">
              <div class="gfx-push-cat-title">${escapeHtml(cat.label)}</div>
              <div class="gfx-push-cat-desc">${escapeHtml(cat.description)}</div>
            </div>
          </div>
          <label class="gfx-switch">
            <input type="checkbox" data-pref-key="${escapeHtml(key)}" ${isOn ? 'checked' : ''} ${!masterEnabled ? 'disabled' : ''}>
            <span class="gfx-switch-slider"></span>
          </label>
        </div>
      `;
    });
    catsHtml += '</div></div>';

    // Connected devices list
    let devicesHtml = '';
    if (state.devices && state.devices.length > 0) {
      devicesHtml = `
        <div>
          <div class="gfx-push-section-title">Connected Devices (${state.devices.length})</div>
          <div style="display:flex;flex-direction:column;gap:7px;">
            ${state.devices
              .map((d) => {
                const isThis = state.currentEndpointHash && d.endpoint_hash === state.currentEndpointHash;
                return `
                  <div class="gfx-push-device-item">
                    <div>
                      <strong style="color:#0f172a;">${escapeHtml(d.device_label)}</strong>
                      ${isThis ? '<span class="gfx-push-pill">This device</span>' : ''}
                    </div>
                    <button type="button" class="gfx-push-btn gfx-push-btn-outline" style="padding:4px 9px;font-size:11px;"
                      data-remove-device="${d.id}" data-is-current="${isThis ? '1' : '0'}">Remove</button>
                  </div>
                `;
              })
              .join('')}
          </div>
        </div>
      `;
    }

    bodyEl.innerHTML = deviceHtml + catsHtml + devicesHtml;

    // Bind handlers
    const enableBtn = document.getElementById('gfxPushEnableBtn');
    if (enableBtn) {
      enableBtn.addEventListener('click', () => subscribeCurrentDevice(false));
    }
    const disableBtn = document.getElementById('gfxPushDisableBtn');
    if (disableBtn) {
      disableBtn.addEventListener('click', () => unsubscribeCurrentDevice(false));
    }
    const testBtn = document.getElementById('gfxPushTestBtn');
    if (testBtn) {
      testBtn.addEventListener('click', sendTestNotification);
    }

    bodyEl.querySelectorAll('input[data-pref-key]').forEach((chk) => {
      chk.addEventListener('change', (e) => {
        const key = e.target.getAttribute('data-pref-key');
        togglePreference(key, e.target.checked);
      });
    });

    bodyEl.querySelectorAll('[data-remove-device]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = parseInt(btn.getAttribute('data-remove-device'), 10);
        const isCurrent = btn.getAttribute('data-is-current') === '1';
        removeDevice(id, isCurrent);
      });
    });
  }

  async function openSettings() {
    const overlay = ensureModalElement();
    overlay.classList.add('open');
    document.body.style.overflow = 'hidden';
    await refreshState();
    renderModalBody();
  }

  function closeSettings() {
    const overlay = document.getElementById('gfxPushSettingsOverlay');
    if (overlay) overlay.classList.remove('open');
    document.body.style.overflow = '';
  }

  // ── Non-Intrusive Opt-In Prompt for Installed PWAs ───────────────────────────
  function removeOptInBanner() {
    const el = document.getElementById('gfxPushOptInBanner');
    if (el) el.remove();
  }

  function maybeShowStandaloneOptInBanner() {
    if (!isStandalone() || !supportsPush()) return;
    if (Notification.permission !== 'default' || state.isSubscribed) return;
    if (localStorage.getItem(DEVICE_OPT_OUT_KEY) === '1') return;

    try {
      const ts = parseInt(localStorage.getItem(PROMPT_DISMISS_KEY) || '0', 10);
      if (ts && Date.now() - ts < DISMISS_DAYS * 86400000) return;
    } catch (e) {}

    if (document.getElementById('gfxPushOptInBanner')) return;

    const banner = document.createElement('div');
    banner.id = 'gfxPushOptInBanner';
    banner.style.cssText =
      'position:fixed;bottom:18px;left:50%;transform:translateX(-50%);width:calc(100vw - 28px);max-width:420px;' +
      'background:#ffffff;border:1.5px solid #99f6e4;border-left:4px solid #024442;border-radius:16px;' +
      'padding:12px 14px;box-shadow:0 14px 36px rgba(15,23,42,0.18);display:flex;align-items:center;' +
      'gap:12px;z-index:10055;font-family:inherit;';
    banner.innerHTML =
      '<div style="width:40px;height:40px;border-radius:11px;background:#e6f4f2;color:#024442;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;"><i class="fas fa-bell"></i></div>' +
      '<div style="flex:1;min-width:0;">' +
        '<div style="font-size:13.5px;font-weight:800;color:#0f172a;line-height:1.2;">Enable Push Notifications</div>' +
        '<div style="font-size:11.5px;color:#64748b;margin-top:2px;line-height:1.3;">Get instant alerts for chat, tasks, notices &amp; DPRs.</div>' +
      '</div>' +
      '<button type="button" id="gfxPushBannerEnableBtn" style="background:#024442;color:#fff;border:none;border-radius:10px;padding:8px 13px;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap;">Enable</button>' +
      '<button type="button" id="gfxPushBannerCloseBtn" aria-label="Dismiss" style="background:none;border:none;color:#94a3b8;font-size:18px;line-height:1;padding:2px 4px;cursor:pointer;">&times;</button>';

    document.body.appendChild(banner);

    document.getElementById('gfxPushBannerEnableBtn').addEventListener('click', () => {
      subscribeCurrentDevice(false);
    });
    document.getElementById('gfxPushBannerCloseBtn').addEventListener('click', () => {
      try {
        localStorage.setItem(PROMPT_DISMISS_KEY, String(Date.now()));
      } catch (e) {}
      removeOptInBanner();
    });
  }

  // ── Unsubscribe current device cleanly on logout (prevents cross-user leakage on shared devices) ──
  function hookLogoutUnsubscribe() {
    document.addEventListener('click', (e) => {
      const link = e.target && e.target.closest ? e.target.closest('a[href*="logout.php"]') : null;
      if (!link || !state.isSubscribed) return;
      e.preventDefault();
      const href = link.getAttribute('href');
      let done = false;
      const proceed = () => {
        if (done) return;
        done = true;
        window.location.href = href;
      };
      setTimeout(proceed, 650);
      unsubscribeCurrentDevice(true).finally(proceed);
    });
  }

  // ── Public API ───────────────────────────────────────────────────────────────
  window.GfxPush = {
    openSettings: openSettings,
    closeSettings: closeSettings,
    enable: () => subscribeCurrentDevice(false),
    disable: () => unsubscribeCurrentDevice(false),
    sendTest: sendTestNotification,
    refresh: refreshState,
  };

  window.addEventListener('load', async () => {
    // Clear home-screen app icon badge when user opens the workspace
    if (navigator.clearAppBadge) {
      navigator.clearAppBadge().catch(() => {});
    }
    hookLogoutUnsubscribe();
    await refreshState();
    setTimeout(maybeShowStandaloneOptInBanner, 2200);
  });
})();
