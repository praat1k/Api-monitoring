/* HealthAlpha API Monitoring & Testing Platform - Frontend Controller */
const state = {
  user: null,
  csrfToken: document.querySelector('meta[name="csrf-token"]')?.content || '',
  workspaces: [],
  currentWorkspaceId: null,
  currentView: 'dashboard',
  collections: [],
  endpoints: [],
  environments: [],
  monitors: [],
  channels: [],
  activeEndpointId: null,
  charts: { latency: null, statusDist: null, modalLatency: null },
  editors: { reqBody: null, respBody: null },
  ai: { open: false, conversationId: null, messages: [], status: null, busy: false, lastResponse: null },
};

const $ = (id) => document.getElementById(id);

function toast(msg, type = 'info') {
  const colors = {
    info: 'bg-slate-800 border-sky-500/40 text-slate-100',
    success: 'bg-emerald-950/90 border-emerald-500/50 text-emerald-200',
    error: 'bg-rose-950/90 border-rose-500/50 text-rose-200',
    warn: 'bg-amber-950/90 border-amber-500/50 text-amber-200',
  };
  const el = document.createElement('div');
  el.className = `px-4 py-3 rounded-xl border text-xs font-medium shadow-xl backdrop-blur ${colors[type] || colors.info}`;
  el.textContent = msg;
  $('toast-container').appendChild(el);
  setTimeout(() => el.remove(), 4200);
}

async function api(url, opts = {}) {
  const headers = Object.assign({ 'Content-Type': 'application/json' }, opts.headers || {});
  if (opts.method && ['POST', 'PUT', 'PATCH', 'DELETE'].includes(opts.method.toUpperCase())) {
    headers['X-CSRF-Token'] = state.csrfToken;
  }
  const res = await fetch(url, Object.assign({}, opts, { headers }));
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.error || `Request failed (${res.status})`);
  }
  return data;
}

function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function openModal(title, htmlContent) {
  $('modal-title').textContent = title;
  $('modal-body').innerHTML = htmlContent;
  $('modal-backdrop').classList.remove('hidden');
  if (window.lucide) lucide.createIcons();
}

function closeModal() {
  $('modal-backdrop').classList.add('hidden');
}

window.quickFillLogin = function (email) {
  $('login-email').value = email;
  $('login-password').value = 'HealthAlpha@2026';
};

/* ---------------- AUTHENTICATION & 2FA ---------------- */
async function bootstrap() {
  if (window.lucide) lucide.createIcons();
  initEditors();
  bindGlobalEvents();

  try {
    const me = await api('/api/auth/me');
    if (me.csrf_token) state.csrfToken = me.csrf_token;
    if (me.authenticated && me.user) {
      enterApp(me.user);
    } else {
      $('auth-screen').classList.remove('hidden');
      $('app-shell').classList.add('hidden');
    }
  } catch (e) {
    $('auth-screen').classList.remove('hidden');
  }
}

function enterApp(user) {
  state.user = user;
  $('auth-screen').classList.add('hidden');
  $('app-shell').classList.remove('hidden');
  $('user-name').textContent = user.name;
  $('user-role').textContent = user.role.replace('_', ' ');
  if (user.role === 'super_admin') {
    $('nav-admin').classList.remove('hidden');
  } else {
    $('nav-admin').classList.add('hidden');
  }
  loadWorkspaces();
  maybeAutoStartTour();
}

function initEditors() {
  if (state.editors.reqBody) return;
  state.editors.reqBody = CodeMirror.fromTextArea($('wb-body-textarea'), {
    mode: { name: 'javascript', json: true },
    theme: 'material-darker',
    lineNumbers: true,
    tabSize: 2,
  });
  state.editors.respBody = CodeMirror.fromTextArea($('wb-resp-textarea'), {
    mode: { name: 'javascript', json: true },
    theme: 'material-darker',
    lineNumbers: true,
    readOnly: true,
  });
}

function bindGlobalEvents() {
  $('modal-close').onclick = closeModal;
  $('modal-backdrop').onclick = (e) => { if (e.target === $('modal-backdrop')) closeModal(); };

  $('btn-open-sidebar').onclick = () => $('sidebar').classList.remove('-translate-x-full');
  $('btn-close-sidebar').onclick = () => $('sidebar').classList.add('-translate-x-full');

  $('btn-theme-toggle').onclick = () => {
    document.body.classList.toggle('theme-light');
    if (state.currentView === 'dashboard') loadDashboard();
  };

  $('login-form').onsubmit = async (e) => {
    e.preventDefault();
    try {
      const res = await api('/api/auth/login', {
        method: 'POST',
        body: JSON.stringify({ email: $('login-email').value, password: $('login-password').value }),
      });
      if (res.csrf_token) state.csrfToken = res.csrf_token;
      if (res.requires_2fa) {
        $('login-form').classList.add('hidden');
        $('twofa-form').classList.remove('hidden');
        toast('Enter 6-digit 2FA code', 'info');
      } else {
        enterApp(res.user);
        toast('Welcome back, ' + res.user.name, 'success');
      }
    } catch (err) {
      toast(err.message, 'error');
    }
  };

  $('twofa-form').onsubmit = async (e) => {
    e.preventDefault();
    try {
      const res = await api('/api/auth/verify-2fa', {
        method: 'POST',
        body: JSON.stringify({ code: $('twofa-code').value }),
      });
      if (res.csrf_token) state.csrfToken = res.csrf_token;
      enterApp(res.user);
      toast('2FA verified successfully', 'success');
    } catch (err) {
      toast(err.message, 'error');
    }
  };

  $('btn-show-reset').onclick = () => $('reset-box').classList.toggle('hidden');
  $('btn-request-reset').onclick = async () => {
    try {
      const res = await api('/api/auth/password-reset/request', {
        method: 'POST',
        body: JSON.stringify({ email: $('reset-email').value || $('login-email').value }),
      });
      $('reset-token-panel').classList.remove('hidden');
      $('reset-notice').textContent = res.dev_token_notice || res.message;
      toast('Password reset token generated', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
  $('btn-confirm-reset').onclick = async () => {
    try {
      await api('/api/auth/password-reset/confirm', {
        method: 'POST',
        body: JSON.stringify({ token: $('reset-token').value, new_password: $('reset-new-password').value }),
      });
      $('reset-box').classList.add('hidden');
      toast('Password updated! You can sign in now.', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };

  $('btn-logout').onclick = async () => {
    await api('/api/auth/logout', { method: 'POST' });
    location.reload();
  };

  $('btn-open-security').onclick = openSecurityModal;

  document.querySelectorAll('.nav-item').forEach((btn) => {
    btn.onclick = () => {
      switchView(btn.dataset.view);
      $('sidebar').classList.add('-translate-x-full');
    };
  });

  $('workspace-select').onchange = (e) => {
    state.currentWorkspaceId = Number(e.target.value);
    state.ai.conversationId = null;
    state.ai.messages = [];
    state.ai.lastResponse = null;
    loadCurrentView();
    if (state.ai.open) loadAiAssistant();
  };

  $('btn-new-workspace').onclick = () => {
    openModal('Create Project Workspace', `
      <form id="form-new-ws" class="space-y-3">
        <div><label class="block text-slate-400 mb-1">Workspace Name</label><input id="nw-name" required class="ha-input w-full" placeholder="e.g. Payment Gateway APIs"></div>
        <div><label class="block text-slate-400 mb-1">Description</label><textarea id="nw-desc" class="ha-input w-full" rows="2"></textarea></div>
        <button class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Create Workspace</button>
      </form>
    `);
    $('form-new-ws').onsubmit = async (ev) => {
      ev.preventDefault();
      try {
        const res = await api('/api/workspaces', { method: 'POST', body: JSON.stringify({ name: $('nw-name').value, description: $('nw-desc').value }) });
        closeModal();
        await loadWorkspaces(res.id);
        toast('Workspace created', 'success');
      } catch (err) { toast(err.message, 'error'); }
    };
  };

  $('btn-refresh-view').onclick = loadCurrentView;
  $('btn-header-ai').onclick = () => {
    switchView('workbench');
    toggleAiAssistantPanel(true);
  };
  $('btn-open-guide').onclick = () => switchView('guide');
  $('btn-start-tour').onclick = () => startTour(0);
  $('btn-guide-launch-tour').onclick = () => startTour(0);
  $('btn-guide-reset-checklist').onclick = resetGuideChecklist;
  $('guide-search').oninput = renderGuideModules;
  document.querySelectorAll('.guide-cat-btn').forEach((btn) => {
    btn.onclick = () => {
      state.guideCategory = btn.dataset.guideCat;
      document.querySelectorAll('.guide-cat-btn').forEach((b) => {
        const active = b.dataset.guideCat === state.guideCategory;
        b.className = `guide-cat-btn px-3 py-1 rounded-full ${active ? 'bg-sky-500 text-slate-950 font-semibold' : 'ha-elevated text-slate-300'}`;
      });
      renderGuideModules();
    };
  });
  $('tour-close').onclick = () => closeTour(false);
  $('tour-prev').onclick = () => { if (state.tourStep > 0) renderTourStep(state.tourStep - 1); };
  $('tour-next').onclick = () => {
    const steps = getTourSteps();
    if (state.tourStep < steps.length - 1) renderTourStep(state.tourStep + 1);
    else closeTour(true);
  };
  $('tour-dont-show').onchange = () => {
    if (state.user) {
      if ($('tour-dont-show').checked) localStorage.setItem(tourStorageKey(), '1');
      else localStorage.removeItem(tourStorageKey());
    }
  };

  // Workbench tabs & actions
  document.querySelectorAll('.wb-tab').forEach((tab) => {
    tab.onclick = () => {
      document.querySelectorAll('.wb-tab').forEach((t) => {
        t.classList.remove('border-sky-400', 'text-sky-400');
        t.classList.add('border-transparent', 'text-slate-400');
      });
      tab.classList.add('border-sky-400', 'text-sky-400');
      tab.classList.remove('border-transparent', 'text-slate-400');
      document.querySelectorAll('.wb-panel').forEach((p) => p.classList.add('hidden'));
      $(`wb-panel-${tab.dataset.wbTab}`).classList.remove('hidden');
      if (tab.dataset.wbTab === 'body') setTimeout(() => state.editors.reqBody.refresh(), 50);
    };
  });

  $('wb-auth-type').onchange = () => renderAuthFields($('wb-auth-type').value, {});
  $('wb-body-type').onchange = () => {
    const bt = $('wb-body-type').value;
    $('wb-graphql-vars-wrap').classList.toggle('hidden', bt !== 'graphql');
    state.editors.reqBody.setOption('mode', bt === 'raw' ? 'xml' : { name: 'javascript', json: true });
  };
  $('btn-wb-send').onclick = runWorkbenchRequest;
  $('btn-wb-save').onclick = saveWorkbenchEndpoint;
  $('btn-wb-promote').onclick = openPromoteMonitorModal;
  $('btn-new-collection').onclick = createCollectionPrompt;
  $('btn-import-collection').onclick = openImportModal;
  $('btn-toggle-ai-assistant').onclick = toggleAiAssistantPanel;
  $('btn-ai-close').onclick = () => toggleAiAssistantPanel(false);
  $('btn-ai-clear').onclick = clearAiConversation;
  $('ai-chat-form').onsubmit = (e) => {
    e.preventDefault();
    sendAiMessage($('ai-input').value);
  };
  $('ai-input').onkeydown = (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      sendAiMessage($('ai-input').value);
    }
  };
  document.querySelectorAll('.ai-prompt-chip').forEach((chip) => {
    chip.onclick = () => {
      const prompt = chip.dataset.prompt || chip.textContent || '';
      sendAiMessage(prompt);
    };
  });

  $('btn-new-flow').onclick = () => openFlowEditorModal(null);
  $('btn-new-monitor').onclick = () => openMonitorModal(null);
  $('btn-new-maintenance').onclick = openMaintenanceModal;
  $('btn-new-channel').onclick = () => openChannelModal(null);
  $('btn-new-env').onclick = () => openEnvModal(null);
  $('btn-new-status-page').onclick = openStatusPageModal;
  $('sla-days-select').onchange = loadReportsView;
  $('btn-export-csv').onclick = () => window.location.href = `/api/workspaces/${state.currentWorkspaceId}/reports/sla?days=${$('sla-days-select').value}&format=csv`;
  $('btn-export-pdf').onclick = () => window.location.href = `/api/workspaces/${state.currentWorkspaceId}/reports/sla?days=${$('sla-days-select').value}&format=pdf`;

  $('btn-new-user').onclick = () => openUserModal(null);
  $('btn-save-admin-settings').onclick = saveAdminSettings;
  if ($('btn-fetch-ai-models')) {
    $('btn-fetch-ai-models').onclick = fetchAdminAiModels;
  }
  $('btn-run-worker-now').onclick = async () => {
    try {
      const res = await api('/api/admin/worker/run', { method: 'POST' });
      toast('Worker executed: ' + (res.output || 'Done').trim(), 'success');
      loadCurrentView();
    } catch (err) { toast(err.message, 'error'); }
  };
  $('btn-run-cleanup-now').onclick = async () => {
    try {
      const res = await api('/api/admin/cleanup/run', { method: 'POST' });
      toast('Cleanup executed: ' + (res.output || 'Done').trim(), 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

function switchView(view) {
  state.currentView = view;
  const titles = {
    dashboard: 'Real-Time Observability Dashboard',
    workbench: 'Interactive API Testing Workbench',
    flows: 'Chained API Test Flows (Multi-Step)',
    monitors: 'Automated Synthetic Monitors & Maintenance',
    incidents: 'Incident Lifecycle & Multi-Channel Alerts',
    environments: 'AES-256 Encrypted Environments',
    reports: 'Branded Status Pages & SLA Reports',
    admin: 'Super Admin Security & Governance',
    guide: 'Platform Guide & Interactive Onboarding',
  };
  $('view-title').textContent = titles[view] || 'HealthAlpha';
  document.querySelectorAll('.nav-item').forEach((n) => n.classList.toggle('active', n.dataset.view === view));
  document.querySelectorAll('main > section').forEach((s) => s.classList.add('hidden'));
  $(`view-${view}`).classList.remove('hidden');
  loadCurrentView();
}

async function loadWorkspaces(selectId = null) {
  const res = await api('/api/workspaces');
  state.workspaces = res.workspaces || [];
  const sel = $('workspace-select');
  sel.innerHTML = state.workspaces.map((w) => `<option value="${w.id}">${escapeHtml(w.name)}</option>`).join('');
  if (selectId) state.currentWorkspaceId = selectId;
  else if (!state.currentWorkspaceId && state.workspaces.length) state.currentWorkspaceId = state.workspaces[0].id;
  sel.value = state.currentWorkspaceId;
  loadCurrentView();
}

function loadCurrentView() {
  if (state.currentView === 'guide') {
    loadGuideView();
    return;
  }
  if (state.currentView === 'admin') {
    loadAdminView();
    return;
  }
  if (!state.currentWorkspaceId) return;
  switch (state.currentView) {
    case 'dashboard': loadDashboard(); break;
    case 'workbench': loadWorkbench(); break;
    case 'flows': loadFlows(); break;
    case 'monitors': loadMonitors(); break;
    case 'incidents': loadIncidents(); break;
    case 'environments': loadEnvironments(); break;
    case 'reports': loadReportsView(); break;
  }
}

/* ---------------- 2FA PROFILE SECURITY MODAL ---------------- */
function openSecurityModal() {
  const enabled = !!state.user.two_factor_enabled;
  openModal('Account Security & Two-Factor Authentication (TOTP)', `
    <div class="space-y-4">
      <div class="p-3 rounded-lg ha-elevated flex items-center justify-between">
        <div>
          <div class="font-semibold">TOTP Two-Factor Authentication</div>
          <div class="text-slate-400">Status: <strong class="${enabled ? 'text-emerald-400' : 'text-amber-400'}">${enabled ? 'ENABLED' : 'DISABLED'}</strong></div>
        </div>
        ${enabled
          ? `<button id="btn-dis-2fa" class="px-3 py-1.5 rounded bg-rose-500/20 text-rose-300 border border-rose-500/30 font-semibold">Disable 2FA</button>`
          : `<button id="btn-init-2fa" class="px-3 py-1.5 rounded bg-sky-500 text-slate-950 font-semibold">Setup 2FA</button>`
        }
      </div>
      <div id="twofa-setup-box" class="hidden space-y-3 p-3 rounded-lg border border-sky-500/30 bg-sky-500/5"></div>
    </div>
  `);

  if ($('btn-dis-2fa')) {
    $('btn-dis-2fa').onclick = async () => {
      await api('/api/auth/2fa/disable', { method: 'POST' });
      state.user.two_factor_enabled = false;
      closeModal();
      toast('2FA disabled', 'info');
    };
  }
  if ($('btn-init-2fa')) {
    $('btn-init-2fa').onclick = async () => {
      const res = await api('/api/auth/2fa/setup', { method: 'POST' });
      const box = $('twofa-setup-box');
      box.classList.remove('hidden');
      box.innerHTML = `
        <div class="text-slate-300">Add this TOTP secret to Google Authenticator / Authy:</div>
        <div class="font-mono text-sm font-bold text-sky-400 select-all">${escapeHtml(res.secret)}</div>
        <div class="text-[11px] text-slate-400 break-all">URI: ${escapeHtml(res.provisioning_uri)}</div>
        <div class="text-[11px] text-emerald-400">Current 6-digit code preview: <strong class="font-mono">${escapeHtml(res.current_code_preview)}</strong></div>
        <div class="flex gap-2 pt-1">
          <input id="setup-2fa-code" class="ha-input w-36 font-mono" placeholder="6-digit code">
          <button id="btn-confirm-2fa" class="px-3 py-1.5 rounded bg-emerald-500 text-slate-950 font-semibold">Activate 2FA</button>
        </div>
      `;
      $('btn-confirm-2fa').onclick = async () => {
        try {
          await api('/api/auth/2fa/enable', { method: 'POST', body: JSON.stringify({ code: $('setup-2fa-code').value }) });
          state.user.two_factor_enabled = true;
          closeModal();
          toast('2FA enabled on your account!', 'success');
        } catch (err) { toast(err.message, 'error'); }
      };
    };
  }
}

/* ---------------- DASHBOARD ---------------- */
async function loadDashboard() {
  const wsId = state.currentWorkspaceId;
  const data = await api(`/api/workspaces/${wsId}/dashboard`);
  $('kpi-up').textContent = data.counts.up || 0;
  $('kpi-down').textContent = data.counts.down || 0;
  $('kpi-degraded').textContent = `${data.counts.degraded || 0} / ${data.counts.paused || 0}`;
  $('kpi-uptime').textContent = `${data.uptime_24h}%`;
  $('kpi-p50-p95').textContent = `${data.percentiles.p50} / ${data.percentiles.p95} ms`;
  $('kpi-p99').textContent = `${data.percentiles.p99} ms`;

  // SSL Warning Banner
  const sslBanner = $('ssl-warning-banner');
  if (data.ssl_warnings && data.ssl_warnings.length) {
    sslBanner.classList.remove('hidden');
    sslBanner.innerHTML = `<div><strong>SSL/TLS Certificate Expiry Alert:</strong> ${data.ssl_warnings.map((w) => `${escapeHtml(w.name)} (${w.ssl_expiry_days}d left)`).join(' &bull; ')}</div>`;
  } else {
    sslBanner.classList.add('hidden');
  }

  // Latency Breakdown Chart
  const labels = data.latency_series.map((r) => r.label);
  if (state.charts.latency) state.charts.latency.destroy();
  state.charts.latency = new Chart($('chart-latency'), {
    type: 'bar',
    data: {
      labels,
      datasets: [
        { label: 'DNS', data: data.latency_series.map((r) => r.dns_ms), backgroundColor: '#38bdf8' },
        { label: 'Connect', data: data.latency_series.map((r) => r.connect_ms), backgroundColor: '#818cf8' },
        { label: 'TLS', data: data.latency_series.map((r) => r.tls_ms), backgroundColor: '#c084fc' },
        { label: 'TTFB', data: data.latency_series.map((r) => r.ttfb_ms), backgroundColor: '#f59e0b' },
        { label: 'Download', data: data.latency_series.map((r) => r.download_ms), backgroundColor: '#10b981' },
      ],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      scales: {
        x: { stacked: true, ticks: { color: '#94a3b8', maxTicksLimit: 10 }, grid: { display: false } },
        y: { stacked: true, ticks: { color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.1)' } },
      },
      plugins: { legend: { labels: { color: '#cbd5e1', boxWidth: 12 } } },
    },
  });

  // Status Distribution Chart
  const sd = data.status_distribution;
  if (state.charts.statusDist) state.charts.statusDist.destroy();
  state.charts.statusDist = new Chart($('chart-status-dist'), {
    type: 'doughnut',
    data: {
      labels: ['2xx OK', '3xx Redirect', '4xx Client Err', '5xx / Network Err'],
      datasets: [{
        data: [sd['2xx'], sd['3xx'], sd['4xx'], sd['5xx_err']],
        backgroundColor: ['#10b981', '#38bdf8', '#f59e0b', '#f43f5e'],
        borderWidth: 0,
      }],
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: { legend: { position: 'bottom', labels: { color: '#cbd5e1', boxWidth: 12 } } },
    },
  });

  // Recent Failures Table
  const tbody = $('dashboard-failures-body');
  if (!data.recent_failures.length) {
    tbody.innerHTML = `<tr><td colspan="5" class="py-4 text-center text-slate-500">Zero failures recorded recently.</td></tr>`;
  } else {
    tbody.innerHTML = data.recent_failures.map((f) => `
      <tr>
        <td class="py-2.5 pr-4 font-mono text-slate-400">${escapeHtml(f.checked_at)}</td>
        <td class="py-2.5 pr-4 font-medium">${escapeHtml(f.monitor_name)}</td>
        <td class="py-2.5 pr-4"><span class="px-2 py-0.5 rounded bg-rose-500/15 text-rose-400 font-mono">${f.status_code || 'ERR'}</span></td>
        <td class="py-2.5 pr-4 font-mono">${f.total_ms} ms</td>
        <td class="py-2.5 text-rose-300">${escapeHtml(f.failure_reason || 'Failed')}</td>
      </tr>
    `).join('');
  }
}

/* ---------------- API WORKBENCH ---------------- */
async function loadWorkbench() {
  const wsId = state.currentWorkspaceId;
  const [colRes, envRes] = await Promise.all([
    api(`/api/workspaces/${wsId}/collections`),
    api(`/api/workspaces/${wsId}/environments`),
  ]);
  state.collections = colRes.collections || [];
  state.endpoints = colRes.endpoints || [];
  state.environments = envRes.environments || [];

  $('wb-collection').innerHTML = `<option value="">No Collection</option>` + state.collections.map((c) => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
  $('wb-env').innerHTML = state.environments.map((e) => `<option value="${e.id}" ${e.is_default ? 'selected' : ''}>Env: ${escapeHtml(e.name)}</option>`).join('');

  renderCollectionsTree();
  if (!state.activeEndpointId && state.endpoints.length) {
    loadEndpointIntoWorkbench(state.endpoints[0]);
  }
}

function renderCollectionsTree() {
  const container = $('collections-tree');
  if (!state.collections.length && !state.endpoints.length) {
    container.innerHTML = `<div class="text-slate-500">No collections yet. Create or import Postman/OpenAPI JSON.</div>`;
    return;
  }

  let html = '';
  for (const col of state.collections) {
    const eps = state.endpoints.filter((e) => Number(e.collection_id) === Number(col.id));
    html += `
      <div class="ha-elevated rounded-lg p-2.5 space-y-1.5">
        <div class="flex items-center justify-between font-semibold text-slate-200">
          <span class="truncate">${escapeHtml(col.name)}</span>
          <a href="/api/workspaces/${state.currentWorkspaceId}/collections/${col.id}/export" class="text-[10px] text-sky-400 hover:underline">Export</a>
        </div>
        <div class="space-y-1">
          ${eps.map((ep) => `
            <button onclick="selectEndpoint(${ep.id})" class="w-full flex items-center gap-2 px-2 py-1.5 rounded text-left hover:bg-slate-800/70 ${Number(state.activeEndpointId) === Number(ep.id) ? 'bg-sky-500/15 ring-1 ring-sky-500/40' : ''}">
              <span class="method-badge method-${ep.method}">${ep.method}</span>
              <span class="truncate">${escapeHtml(ep.name)}</span>
            </button>
          `).join('')}
        </div>
      </div>
    `;
  }
  const orphans = state.endpoints.filter((e) => !e.collection_id);
  if (orphans.length) {
    html += `<div class="ha-elevated rounded-lg p-2.5 space-y-1"><div class="font-semibold text-slate-400">Uncategorized</div>${orphans.map((ep) => `<button onclick="selectEndpoint(${ep.id})" class="w-full flex items-center gap-2 px-2 py-1 rounded text-left hover:bg-slate-800/70"><span class="method-badge method-${ep.method}">${ep.method}</span><span class="truncate">${escapeHtml(ep.name)}</span></button>`).join('')}</div>`;
  }
  container.innerHTML = html;
}

window.selectEndpoint = function (id) {
  const ep = state.endpoints.find((e) => Number(e.id) === Number(id));
  if (ep) loadEndpointIntoWorkbench(ep);
};

function loadEndpointIntoWorkbench(ep) {
  if (Number(state.activeEndpointId) !== Number(ep.id)) {
    state.ai.lastResponse = null;
  }
  state.activeEndpointId = ep.id;
  $('wb-name').value = ep.name || '';
  $('wb-collection').value = ep.collection_id || '';
  $('wb-method').value = ep.method || 'GET';
  $('wb-url').value = ep.url || '';

  $('wb-params-rows').innerHTML = '';
  (ep.query_params || []).forEach((p) => addKvRow('wb-params-rows', p.key, p.value));

  $('wb-headers-rows').innerHTML = '';
  (ep.headers || []).forEach((h) => addKvRow('wb-headers-rows', h.key, h.value));

  const auth = ep.auth || { type: 'none' };
  $('wb-auth-type').value = auth.type || 'none';
  renderAuthFields(auth.type || 'none', auth);

  const bt = ep.body_type || 'none';
  $('wb-body-type').value = bt;
  if (bt === 'graphql') {
    $('wb-graphql-vars-wrap').classList.remove('hidden');
    try {
      const g = JSON.parse(ep.body_payload || '{}');
      state.editors.reqBody.setValue(g.query || '');
      $('wb-graphql-vars').value = g.variables ? JSON.stringify(g.variables, null, 2) : '{}';
    } catch {
      state.editors.reqBody.setValue(ep.body_payload || '');
    }
  } else {
    $('wb-graphql-vars-wrap').classList.add('hidden');
    state.editors.reqBody.setValue(ep.body_payload || '');
  }

  $('wb-assertions-rows').innerHTML = '';
  (ep.assertions || []).forEach((a) => addAssertionRow('wb-assertions-rows', a));
  renderCollectionsTree();
}

window.addKvRow = function (containerId, key = '', val = '') {
  const row = document.createElement('div');
  row.className = 'flex gap-2 items-center';
  row.innerHTML = `
    <input class="ha-input flex-1 text-xs font-mono kv-key" placeholder="Key" value="${escapeHtml(key)}">
    <input class="ha-input flex-1 text-xs font-mono kv-val" placeholder="Value" value="${escapeHtml(val)}">
    <button type="button" onclick="this.parentElement.remove()" class="px-2 py-1 text-rose-400 hover:bg-rose-500/10 rounded">&times;</button>
  `;
  $(containerId).appendChild(row);
};

function readKvRows(containerId) {
  return Array.from($(containerId).children).map((r) => ({
    key: r.querySelector('.kv-key').value.trim(),
    value: r.querySelector('.kv-val').value,
    enabled: true,
  })).filter((x) => x.key !== '');
}

function renderAuthFields(type, auth) {
  const wrap = $('wb-auth-fields');
  if (type === 'bearer') {
    wrap.innerHTML = `<input id="auth-token" class="ha-input col-span-2 font-mono" placeholder="Bearer Token (supports {{access_token}})" value="${escapeHtml(auth.token || '')}">`;
  } else if (type === 'basic') {
    wrap.innerHTML = `
      <input id="auth-user" class="ha-input" placeholder="Username" value="${escapeHtml(auth.username || '')}">
      <input id="auth-pass" type="password" class="ha-input" placeholder="Password" value="${escapeHtml(auth.password || '')}">`;
  } else if (type === 'apikey') {
    wrap.innerHTML = `
      <input id="auth-key-name" class="ha-input" placeholder="Key Name (e.g. X-API-Key)" value="${escapeHtml(auth.key_name || '')}">
      <input id="auth-key-val" class="ha-input font-mono" placeholder="Key Value" value="${escapeHtml(auth.key_value || '')}">
      <select id="auth-key-in" class="ha-input"><option value="header" ${auth.in !== 'query' ? 'selected' : ''}>Header</option><option value="query" ${auth.in === 'query' ? 'selected' : ''}>Query Param</option></select>`;
  } else if (type === 'oauth2_client_credentials') {
    wrap.innerHTML = `
      <input id="auth-oauth-url" class="ha-input col-span-2 font-mono" placeholder="Token URL" value="${escapeHtml(auth.token_url || '')}">
      <input id="auth-oauth-cid" class="ha-input" placeholder="Client ID" value="${escapeHtml(auth.client_id || '')}">
      <input id="auth-oauth-csec" type="password" class="ha-input" placeholder="Client Secret" value="${escapeHtml(auth.client_secret || '')}">
      <input id="auth-oauth-scope" class="ha-input col-span-2" placeholder="Scope (optional)" value="${escapeHtml(auth.scope || '')}">`;
  } else {
    wrap.innerHTML = '';
  }
}

function readAuthConfig() {
  const type = $('wb-auth-type').value;
  if (type === 'bearer') return { type, token: $('auth-token')?.value || '' };
  if (type === 'basic') return { type, username: $('auth-user')?.value || '', password: $('auth-pass')?.value || '' };
  if (type === 'apikey') return { type, key_name: $('auth-key-name')?.value || '', key_value: $('auth-key-val')?.value || '', in: $('auth-key-in')?.value || 'header' };
  if (type === 'oauth2_client_credentials') {
    return {
      type,
      token_url: $('auth-oauth-url')?.value || '',
      client_id: $('auth-oauth-cid')?.value || '',
      client_secret: $('auth-oauth-csec')?.value || '',
      scope: $('auth-oauth-scope')?.value || '',
    };
  }
  return { type: 'none' };
}

window.addAssertionRow = function (containerId, rule = {}) {
  const row = document.createElement('div');
  row.className = 'grid grid-cols-12 gap-2 items-center';
  row.innerHTML = `
    <select class="ha-input col-span-3 text-xs asr-type">
      <option value="status_code" ${rule.type === 'status_code' ? 'selected' : ''}>Status Code</option>
      <option value="latency_sla" ${rule.type === 'latency_sla' ? 'selected' : ''}>Latency SLA (ms)</option>
      <option value="json_path" ${rule.type === 'json_path' ? 'selected' : ''}>JSONPath</option>
      <option value="header" ${rule.type === 'header' ? 'selected' : ''}>Response Header</option>
      <option value="body" ${rule.type === 'body' ? 'selected' : ''}>Body Match</option>
      <option value="ssl_expiry" ${rule.type === 'ssl_expiry' ? 'selected' : ''}>SSL Expiry (days)</option>
    </select>
    <input class="ha-input col-span-3 text-xs font-mono asr-target" placeholder="Target ($.data.id / Header)" value="${escapeHtml(rule.target || '')}">
    <select class="ha-input col-span-2 text-xs asr-op">
      <option value="equals" ${rule.operator === 'equals' ? 'selected' : ''}>equals</option>
      <option value="range" ${rule.operator === 'range' ? 'selected' : ''}>range</option>
      <option value="less_than" ${rule.operator === 'less_than' ? 'selected' : ''}>less_than</option>
      <option value="greater_than" ${rule.operator === 'greater_than' ? 'selected' : ''}>greater_than</option>
      <option value="exists" ${rule.operator === 'exists' ? 'selected' : ''}>exists</option>
      <option value="type_is" ${rule.operator === 'type_is' ? 'selected' : ''}>type_is</option>
      <option value="contains" ${rule.operator === 'contains' ? 'selected' : ''}>contains</option>
      <option value="regex" ${rule.operator === 'regex' ? 'selected' : ''}>regex</option>
    </select>
    <input class="ha-input col-span-3 text-xs font-mono asr-exp" placeholder="Expected (200 / 200-299)" value="${escapeHtml(rule.expected || '')}">
    <button type="button" onclick="this.parentElement.remove()" class="col-span-1 text-rose-400 hover:bg-rose-500/10 rounded py-1">&times;</button>
  `;
  $(containerId).appendChild(row);
};

function readAssertions(containerId) {
  return Array.from($(containerId).children).map((r) => ({
    type: r.querySelector('.asr-type').value,
    target: r.querySelector('.asr-target').value.trim(),
    operator: r.querySelector('.asr-op').value,
    expected: r.querySelector('.asr-exp').value,
  }));
}

function buildWorkbenchPayload() {
  const bt = $('wb-body-type').value;
  let bodyPayload = state.editors.reqBody.getValue();
  if (bt === 'graphql') {
    let vars = {};
    try { vars = JSON.parse($('wb-graphql-vars').value || '{}'); } catch {}
    bodyPayload = JSON.stringify({ query: bodyPayload, variables: vars });
  }
  return {
    id: state.activeEndpointId || 0,
    collection_id: $('wb-collection').value || null,
    environment_id: $('wb-env').value || null,
    name: $('wb-name').value || 'Untitled Endpoint',
    method: $('wb-method').value,
    url: $('wb-url').value,
    query_params: readKvRows('wb-params-rows'),
    headers: readKvRows('wb-headers-rows'),
    auth: readAuthConfig(),
    body_type: bt,
    body_payload: bodyPayload,
    assertions: readAssertions('wb-assertions-rows'),
  };
}

function renderLiveResponse(r, ev) {
  state.ai.lastResponse = { response: r, assertion_eval: ev };
  const ok = r.status_code >= 200 && r.status_code < 300 && !r.curl_error;
  $('resp-status-badge').textContent = r.curl_error ? 'ERR' : `HTTP ${r.status_code}`;
  $('resp-status-badge').className = `px-2 py-0.5 rounded font-mono font-bold ${ok ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'}`;
  $('resp-total-ms').textContent = `${r.total_ms} ms (${r.size_bytes} B)`;
  $('resp-ssl-badge').textContent = r.ssl_expiry_days !== null && r.ssl_expiry_days !== undefined ? `SSL: ${r.ssl_expiry_days}d left` : '';
  $('resp-timings-bar').innerHTML = `<span>DNS:${r.dns_ms}ms</span><span>TCP:${r.connect_ms}ms</span><span>TLS:${r.tls_ms}ms</span><span>TTFB:${r.ttfb_ms}ms</span><span>DL:${r.download_ms}ms</span>`;

  let bodyDisplay = r.body || r.curl_error || '';
  try {
    const parsed = JSON.parse(bodyDisplay);
    bodyDisplay = JSON.stringify(parsed, null, 2);
  } catch {}
  state.editors.respBody.setValue(bodyDisplay);
  $('wb-resp-headers').textContent = Object.entries(r.headers || {}).map(([k, v]) => `${k}: ${v}`).join('\n');

  $('resp-assertions-summary').innerHTML = ((ev && ev.results) || []).map((a) => `
    <div class="px-2.5 py-1.5 rounded text-xs flex items-center justify-between ${a.passed ? 'bg-emerald-500/10 text-emerald-300 border border-emerald-500/20' : 'bg-rose-500/10 text-rose-300 border border-rose-500/20'}">
      <span>${escapeHtml(a.message)}</span>
      <span class="font-bold uppercase">${a.passed ? 'PASS' : 'FAIL'}</span>
    </div>
  `).join('');
}

async function runWorkbenchRequest() {
  const payload = buildWorkbenchPayload();
  $('resp-status-badge').textContent = 'Running...';
  try {
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/workbench/execute`, {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    renderLiveResponse(res.response, res.assertion_eval);
  } catch (err) {
    $('resp-status-badge').textContent = 'ERR';
    toast(err.message, 'error');
  }
}

async function saveWorkbenchEndpoint() {
  try {
    const payload = buildWorkbenchPayload();
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/endpoints`, { method: 'POST', body: JSON.stringify(payload) });
    state.activeEndpointId = res.id;
    await loadWorkbench();
    toast('Endpoint saved to collection', 'success');
  } catch (err) { toast(err.message, 'error'); }
}

function createCollectionPrompt() {
  openModal('Create API Collection', `
    <form id="form-col" class="space-y-3">
      <input id="col-name" required class="ha-input w-full" placeholder="Collection Name (e.g. Billing APIs)">
      <textarea id="col-desc" class="ha-input w-full" rows="2" placeholder="Description"></textarea>
      <button class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Create</button>
    </form>
  `);
  $('form-col').onsubmit = async (e) => {
    e.preventDefault();
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/collections`, { method: 'POST', body: JSON.stringify({ name: $('col-name').value, description: $('col-desc').value }) });
      closeModal();
      await loadWorkbench();
      toast('Collection created', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

function openImportModal() {
  openModal('Import Postman v2.1 or OpenAPI 3.0 JSON', `
    <div class="space-y-3">
      <input type="file" id="import-file" accept=".json" class="ha-input w-full text-xs">
      <textarea id="import-json-text" class="ha-input w-full h-48 font-mono text-xs" placeholder="Or paste Postman v2.1 / OpenAPI 3.0 JSON here..."></textarea>
      <button id="btn-do-import" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Import Collection</button>
    </div>
  `);
  $('import-file').onchange = async (e) => {
    const f = e.target.files[0];
    if (f) $('import-json-text').value = await f.text();
  };
  $('btn-do-import').onclick = async () => {
    try {
      const res = await api(`/api/workspaces/${state.currentWorkspaceId}/collections/import`, {
        method: 'POST',
        body: JSON.stringify({ content: $('import-json-text').value }),
      });
      closeModal();
      await loadWorkbench();
      toast(`Imported ${res.imported_endpoints} endpoints (${res.format})`, 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

async function openPromoteMonitorModal() {
  if (!state.activeEndpointId) {
    await saveWorkbenchEndpoint();
  }
  openMonitorModal({
    endpoint_id: state.activeEndpointId,
    name: ($('wb-name').value || 'API Monitor') + ' Monitor',
    environment_id: $('wb-env').value,
    assertions: readAssertions('wb-assertions-rows'),
  });
}

/* ---------------- CHAINED TEST FLOWS ---------------- */
async function loadFlows() {
  const wsId = state.currentWorkspaceId;
  const [flowRes, colRes, envRes] = await Promise.all([
    api(`/api/workspaces/${wsId}/flows`),
    api(`/api/workspaces/${wsId}/collections`),
    api(`/api/workspaces/${wsId}/environments`),
  ]);
  state.endpoints = colRes.endpoints || [];
  state.environments = envRes.environments || [];

  const list = $('flows-list');
  if (!flowRes.flows.length) {
    list.innerHTML = `<div class="ha-surface rounded-xl p-6 text-center text-xs text-slate-400">No chained test flows yet. Click "+ New Chained Flow" to build a multi-step regression suite.</div>`;
    return;
  }

  list.innerHTML = flowRes.flows.map((f) => `
    <div class="ha-surface rounded-xl p-5 space-y-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h4 class="font-semibold text-sm">${escapeHtml(f.name)}</h4>
          <p class="text-xs text-slate-400">${escapeHtml(f.description || '')}</p>
        </div>
        <div class="flex gap-2">
          <button onclick="runFlow(${f.id})" class="px-3.5 py-1.5 rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 font-semibold text-xs">Run Flow</button>
          <button onclick='editFlow(${JSON.stringify(f).replace(/'/g, "&#39;")})' class="px-3 py-1.5 rounded-lg ha-elevated text-xs">Edit</button>
        </div>
      </div>
      <div class="flex flex-wrap gap-2 items-center text-xs">
        ${f.steps.map((s, idx) => `
          <div class="px-2.5 py-1.5 rounded-lg ha-elevated flex items-center gap-2">
            <span class="font-bold text-sky-400">#${idx + 1}</span>
            <span class="method-badge method-${s.method}">${s.method}</span>
            <span>${escapeHtml(s.endpoint_name)}</span>
            ${(s.extract_rules || []).length ? `<span class="text-[10px] text-amber-400 font-mono">-> ${s.extract_rules.map((r) => '{{' + r.variable + '}}').join(',')}</span>` : ''}
          </div>
          ${idx < f.steps.length - 1 ? '<span class="text-slate-500">&rarr;</span>' : ''}
        `).join('')}
      </div>
      ${f.recent_runs && f.recent_runs.length ? `
        <div class="pt-2 border-t border-slate-800/70 flex flex-wrap gap-3 text-[11px] text-slate-400">
          ${f.recent_runs.map((r) => `
            <a href="/api/workspaces/${wsId}/flows/runs/${r.id}/export" class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded bg-slate-800/70 hover:bg-slate-700">
              <span class="w-2 h-2 rounded-full ${r.status === 'passed' ? 'bg-emerald-400' : 'bg-rose-400'}"></span>
              <span>${r.passed_steps}/${r.total_steps} (${r.total_ms}ms)</span>
              <span class="text-sky-400">Export</span>
            </a>
          `).join('')}
        </div>
      ` : ''}
    </div>
  `).join('');
}

window.runFlow = async function (flowId) {
  try {
    toast('Executing multi-step chained flow...', 'info');
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/flows/${flowId}/run`, { method: 'POST' });
    const out = $('flow-run-output');
    out.classList.remove('hidden');
    out.innerHTML = `
      <div class="flex items-center justify-between">
        <div class="flex items-center gap-3">
          <span class="px-2.5 py-1 rounded text-xs font-bold uppercase ${res.status === 'passed' ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'}">${res.status}</span>
          <span class="text-sm font-semibold">${res.passed_steps} / ${res.total_steps} Steps Passed (${res.total_ms} ms)</span>
        </div>
        <a href="/api/workspaces/${state.currentWorkspaceId}/flows/runs/${res.run_id}/export" class="px-3 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-xs text-sky-400">Download Regression Report (JSON)</a>
      </div>
      <div class="space-y-2">
        ${res.steps.map((s) => `
          <div class="p-3 rounded-lg ha-elevated space-y-1 text-xs">
            <div class="flex items-center justify-between">
              <div class="flex items-center gap-2">
                <span class="font-bold text-sky-400">Step ${s.step_order}</span>
                <span class="method-badge method-${s.method}">${s.method}</span>
                <span class="font-semibold">${escapeHtml(s.endpoint_name)}</span>
                <span class="font-mono text-slate-400">${escapeHtml(s.resolved_url)}</span>
              </div>
              <div class="flex items-center gap-2 font-mono">
                <span>HTTP ${s.status_code}</span>
                <span>${s.total_ms}ms</span>
                <span class="${s.passed ? 'text-emerald-400' : 'text-rose-400'} font-bold">${s.passed ? 'PASS' : 'FAIL'}</span>
              </div>
            </div>
            ${Object.keys(s.extracted_variables || {}).length ? `<div class="text-amber-300 font-mono text-[11px]">Extracted Variables: ${escapeHtml(JSON.stringify(s.extracted_variables))}</div>` : ''}
          </div>
        `).join('')}
      </div>
    `;
    loadFlows();
  } catch (err) { toast(err.message, 'error'); }
};

window.editFlow = (f) => openFlowEditorModal(f);

function openFlowEditorModal(flow) {
  const epOpts = state.endpoints.map((e) => `<option value="${e.id}">${e.method} - ${escapeHtml(e.name)}</option>`).join('');
  const envOpts = `<option value="">Default Env</option>` + state.environments.map((e) => `<option value="${e.id}">${escapeHtml(e.name)}</option>`).join('');
  openModal(flow ? 'Edit Chained Flow' : 'New Chained API Test Flow', `
    <div class="space-y-3">
      <input id="fl-name" class="ha-input w-full" placeholder="Flow Name" value="${escapeHtml(flow?.name || '')}">
      <input id="fl-desc" class="ha-input w-full" placeholder="Description" value="${escapeHtml(flow?.description || '')}">
      <select id="fl-env" class="ha-input w-full">${envOpts}</select>
      <div class="font-semibold text-slate-300 pt-2">Sequential Steps</div>
      <div id="fl-steps-wrap" class="space-y-2"></div>
      <button type="button" id="btn-add-fl-step" class="text-sky-400 hover:underline">+ Add Step</button>
      <div class="pt-3"><button id="btn-save-flow" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Save Flow</button></div>
    </div>
  `);
  if (flow?.environment_id) $('fl-env').value = flow.environment_id;

  const addStep = (st = {}) => {
    const ext = (st.extract_rules || [])[0] || { variable: '', json_path: '' };
    const div = document.createElement('div');
    div.className = 'p-2.5 rounded ha-elevated grid grid-cols-12 gap-2 items-center';
    div.innerHTML = `
      <select class="ha-input col-span-5 text-xs fl-ep">${epOpts}</select>
      <input class="ha-input col-span-3 text-xs font-mono fl-var" placeholder="Extract var (e.g. access_token)" value="${escapeHtml(ext.variable || '')}">
      <input class="ha-input col-span-3 text-xs font-mono fl-jp" placeholder="JSONPath (data.access_token)" value="${escapeHtml(ext.json_path || '')}">
      <button type="button" onclick="this.parentElement.remove()" class="col-span-1 text-rose-400">&times;</button>
    `;
    if (st.endpoint_id) div.querySelector('.fl-ep').value = st.endpoint_id;
    $('fl-steps-wrap').appendChild(div);
  };

  (flow?.steps || [{}]).forEach(addStep);
  $('btn-add-fl-step').onclick = () => addStep({});
  $('btn-save-flow').onclick = async () => {
    const steps = Array.from($('fl-steps-wrap').children).map((row) => {
      const v = row.querySelector('.fl-var').value.trim();
      const jp = row.querySelector('.fl-jp').value.trim();
      return {
        endpoint_id: Number(row.querySelector('.fl-ep').value),
        extract_rules: (v && jp) ? [{ variable: v, json_path: jp }] : [],
        assertions: [],
      };
    });
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/flows`, {
        method: 'POST',
        body: JSON.stringify({ id: flow?.id || 0, name: $('fl-name').value, description: $('fl-desc').value, environment_id: $('fl-env').value || null, steps }),
      });
      closeModal();
      loadFlows();
      toast('Chained flow saved', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

/* ---------------- MONITORS & MAINTENANCE ---------------- */
async function loadMonitors() {
  const wsId = state.currentWorkspaceId;
  const [monRes, mwRes, colRes, envRes, chRes] = await Promise.all([
    api(`/api/workspaces/${wsId}/monitors`),
    api(`/api/workspaces/${wsId}/maintenance`),
    api(`/api/workspaces/${wsId}/collections`),
    api(`/api/workspaces/${wsId}/environments`),
    api(`/api/workspaces/${wsId}/alert-channels`),
  ]);
  state.monitors = monRes.monitors || [];
  state.endpoints = colRes.endpoints || [];
  state.environments = envRes.environments || [];
  state.channels = chRes.channels || [];

  const tbody = $('monitors-table-body');
  if (!state.monitors.length) {
    tbody.innerHTML = `<tr><td colspan="7" class="py-6 text-center text-slate-500">No monitors configured.</td></tr>`;
  } else {
    tbody.innerHTML = state.monitors.map((m) => {
      const badge = {
        up: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30',
        down: 'bg-rose-500/15 text-rose-400 border-rose-500/30',
        degraded: 'bg-amber-500/15 text-amber-400 border-amber-500/30',
        paused: 'bg-slate-700/50 text-slate-300 border-slate-600',
        pending: 'bg-sky-500/15 text-sky-400 border-sky-500/30',
      }[m.current_status] || 'bg-slate-800 text-slate-400';

      const ivLabel = m.interval_sec >= 3600 ? `${m.interval_sec / 3600}h` : `${m.interval_sec / 60}m`;
      return `
        <tr class="hover:bg-slate-800/30">
          <td class="py-3 px-4">
            <div class="font-semibold">${escapeHtml(m.name)}</div>
            <div class="text-[11px] font-mono text-slate-400">${m.method} ${escapeHtml(m.url)}</div>
          </td>
          <td class="py-3 px-4"><span class="px-2 py-0.5 rounded-full text-[11px] font-bold uppercase border ${badge}">${m.current_status}</span></td>
          <td class="py-3 px-4 font-mono">${ivLabel}</td>
          <td class="py-3 px-4 font-semibold">${m.uptime_24h}%</td>
          <td class="py-3 px-4 font-mono">${m.avg_ms_24h} ms</td>
          <td class="py-3 px-4 font-mono">${m.ssl_expiry_days !== null ? `<span class="${m.ssl_expiry_days <= 7 ? 'text-rose-400 font-bold' : m.ssl_expiry_days <= 30 ? 'text-amber-400' : 'text-emerald-400'}">${m.ssl_expiry_days}d</span>` : 'N/A'}</td>
          <td class="py-3 px-4 text-right space-x-1">
            <button onclick="runMonitorNow(${m.id})" class="px-2 py-1 rounded bg-sky-500/20 text-sky-300 hover:bg-sky-500/30">Run</button>
            <button onclick="inspectMonitorLogs(${m.id}, '${escapeHtml(m.name)}')" class="px-2 py-1 rounded bg-slate-800 hover:bg-slate-700">Logs</button>
            <button onclick="toggleMonitor(${m.id})" class="px-2 py-1 rounded bg-slate-800 hover:bg-slate-700">${m.is_active ? 'Pause' : 'Resume'}</button>
            <button onclick='openMonitorModal(${JSON.stringify(m).replace(/'/g, "&#39;")})' class="px-2 py-1 rounded bg-slate-800 hover:bg-slate-700">Edit</button>
          </td>
        </tr>
      `;
    }).join('');
  }

  const mwEl = $('maintenance-list');
  mwEl.innerHTML = mwRes.maintenance_windows.length ? mwRes.maintenance_windows.map((mw) => `
    <div class="p-3 rounded-lg ha-elevated flex items-center justify-between">
      <div>
        <span class="font-semibold">${escapeHtml(mw.title)}</span>
        <span class="text-slate-400 ml-2">(${escapeHtml(mw.monitor_name || 'All Monitors')})</span>
        <div class="text-[11px] font-mono text-slate-400">${escapeHtml(mw.starts_at)} &rarr; ${escapeHtml(mw.ends_at)}</div>
      </div>
      <button onclick="deleteMaintenance(${mw.id})" class="text-rose-400 hover:underline">Delete</button>
    </div>
  `).join('') : `<div class="text-slate-500">No scheduled maintenance windows.</div>`;
}

window.runMonitorNow = async function (monId) {
  try {
    toast('Executing synthetic check...', 'info');
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/monitors/${monId}/run`, { method: 'POST' });
    toast(`Check finished: HTTP ${res.response.status_code} (${res.response.total_ms} ms) — ${res.assertion_eval.passed ? 'PASS' : 'FAIL'}`, res.assertion_eval.passed ? 'success' : 'error');
    loadMonitors();
  } catch (err) { toast(err.message, 'error'); }
};

window.toggleMonitor = async function (monId) {
  try {
    await api(`/api/workspaces/${state.currentWorkspaceId}/monitors/${monId}/toggle`, { method: 'POST' });
    loadMonitors();
  } catch (err) { toast(err.message, 'error'); }
};

window.inspectMonitorLogs = async function (monId, name) {
  const res = await api(`/api/workspaces/${state.currentWorkspaceId}/monitors/${monId}/logs?limit=30`);
  const logs = res.logs || [];
  openModal(`Telemetry & Execution Logs: ${name}`, `
    <div class="h-48"><canvas id="modal-mon-chart"></canvas></div>
    <div class="max-h-64 overflow-y-auto">
      <table class="w-full text-left text-[11px]">
        <thead class="text-slate-400 border-b border-slate-800">
          <tr><th class="py-1.5">Time</th><th>HTTP</th><th>DNS/TCP/TLS/TTFB</th><th>Total</th><th>Result</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-800/60">
          ${logs.map((l) => `
            <tr>
              <td class="py-1.5 font-mono text-slate-400">${escapeHtml(l.checked_at)}</td>
              <td class="py-1.5 font-mono">${l.status_code}</td>
              <td class="py-1.5 font-mono text-slate-400">${l.dns_ms}/${l.connect_ms}/${l.tls_ms}/${l.ttfb_ms}</td>
              <td class="py-1.5 font-mono">${l.total_ms}ms</td>
              <td class="py-1.5 ${l.is_success ? 'text-emerald-400' : 'text-rose-400'}">${l.is_success ? 'UP' : escapeHtml(l.failure_reason || 'FAIL')}</td>
            </tr>
          `).join('')}
        </tbody>
      </table>
    </div>
  `);
  const rev = [...logs].reverse();
  if (state.charts.modalLatency) state.charts.modalLatency.destroy();
  state.charts.modalLatency = new Chart($('modal-mon-chart'), {
    type: 'line',
    data: {
      labels: rev.map((l) => l.checked_at.slice(11, 16)),
      datasets: [{ label: 'Total ms', data: rev.map((l) => l.total_ms), borderColor: '#38bdf8', tension: 0.3, fill: false }],
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } },
  });
};

window.openMonitorModal = function (mon) {
  const epOpts = state.endpoints.map((e) => `<option value="${e.id}">${e.method} - ${escapeHtml(e.name)}</option>`).join('');
  const envOpts = `<option value="">Default Env</option>` + state.environments.map((e) => `<option value="${e.id}">${escapeHtml(e.name)}</option>`).join('');
  const chChecks = state.channels.map((c) => `
    <label class="inline-flex items-center gap-1.5 mr-3">
      <input type="checkbox" class="mon-ch" value="${c.id}" ${(mon?.alert_channels || []).includes(c.id) ? 'checked' : ''}>
      <span>${escapeHtml(c.name)}</span>
    </label>
  `).join('');

  openModal(mon?.id ? 'Edit Synthetic Monitor' : 'Create Automated Monitor', `
    <div class="space-y-3">
      <div class="grid grid-cols-2 gap-3">
        <div><label class="block text-slate-400 mb-1">Monitor Name</label><input id="mon-name" class="ha-input w-full" value="${escapeHtml(mon?.name || '')}"></div>
        <div><label class="block text-slate-400 mb-1">Endpoint</label><select id="mon-ep" class="ha-input w-full">${epOpts}</select></div>
        <div><label class="block text-slate-400 mb-1">Environment</label><select id="mon-env" class="ha-input w-full">${envOpts}</select></div>
        <div><label class="block text-slate-400 mb-1">Polling Interval</label>
          <select id="mon-interval" class="ha-input w-full">
            <option value="60">Every 1 minute</option><option value="180">Every 3 minutes</option>
            <option value="300">Every 5 minutes</option><option value="900">Every 15 minutes</option>
            <option value="1800">Every 30 minutes</option><option value="3600">Every 1 hour</option>
            <option value="21600">Every 6 hours</option><option value="86400">Every 24 hours</option>
          </select>
        </div>
        <div><label class="block text-slate-400 mb-1">Anti-Flap Retries (1-2)</label><input id="mon-retries" type="number" min="0" max="2" class="ha-input w-full" value="${mon?.retry_count ?? 2}"></div>
        <div><label class="block text-slate-400 mb-1">Failure Threshold (Consecutive)</label><input id="mon-thresh" type="number" min="1" max="5" class="ha-input w-full" value="${mon?.failure_threshold ?? 2}"></div>
      </div>
      <div><label class="block text-slate-400 mb-1">Alert Channels</label><div>${chChecks || '<span class="text-slate-500">All active workspace channels</span>'}</div></div>
      <div>
        <div class="flex justify-between items-center mb-1"><span class="text-slate-400">Assertions</span><button type="button" onclick="addAssertionRow('mon-asr-wrap')" class="text-sky-400">+ Add Rule</button></div>
        <div id="mon-asr-wrap" class="space-y-2"></div>
      </div>
      <button id="btn-save-mon" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Save Monitor</button>
    </div>
  `);
  if (mon?.endpoint_id) $('mon-ep').value = mon.endpoint_id;
  if (mon?.environment_id) $('mon-env').value = mon.environment_id;
  if (mon?.interval_sec) $('mon-interval').value = mon.interval_sec;
  (mon?.assertions?.length ? mon.assertions : [{ type: 'status_code', operator: 'range', expected: '200-299' }]).forEach((a) => addAssertionRow('mon-asr-wrap', a));

  $('btn-save-mon').onclick = async () => {
    const chIds = Array.from(document.querySelectorAll('.mon-ch:checked')).map((c) => Number(c.value));
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/monitors`, {
        method: 'POST',
        body: JSON.stringify({
          id: mon?.id || 0,
          name: $('mon-name').value,
          endpoint_id: Number($('mon-ep').value),
          environment_id: $('mon-env').value ? Number($('mon-env').value) : null,
          interval_sec: Number($('mon-interval').value),
          retry_count: Number($('mon-retries').value),
          failure_threshold: Number($('mon-thresh').value),
          alert_channels: chIds,
          assertions: readAssertions('mon-asr-wrap'),
        }),
      });
      closeModal();
      if (state.currentView === 'monitors') loadMonitors();
      toast('Monitor saved and scheduled!', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
};

function openMaintenanceModal() {
  const monOpts = `<option value="">All Workspace Monitors</option>` + state.monitors.map((m) => `<option value="${m.id}">${escapeHtml(m.name)}</option>`).join('');
  openModal('Schedule Maintenance Window', `
    <div class="space-y-3">
      <input id="mw-title" class="ha-input w-full" placeholder="Title (e.g. DB Upgrade Suppression)">
      <select id="mw-mon" class="ha-input w-full">${monOpts}</select>
      <div class="grid grid-cols-2 gap-2">
        <div><label class="text-slate-400 block mb-1">Starts At</label><input id="mw-start" type="datetime-local" class="ha-input w-full"></div>
        <div><label class="text-slate-400 block mb-1">Ends At</label><input id="mw-end" type="datetime-local" class="ha-input w-full"></div>
      </div>
      <button id="btn-save-mw" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Create Window</button>
    </div>
  `);
  $('btn-save-mw').onclick = async () => {
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/maintenance`, {
        method: 'POST',
        body: JSON.stringify({ title: $('mw-title').value, monitor_id: $('mw-mon').value || null, starts_at: $('mw-start').value, ends_at: $('mw-end').value }),
      });
      closeModal();
      loadMonitors();
      toast('Maintenance window created', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

window.deleteMaintenance = async (id) => {
  await api(`/api/workspaces/${state.currentWorkspaceId}/maintenance/${id}`, { method: 'DELETE' });
  loadMonitors();
};

/* ---------------- INCIDENTS & ALERT CHANNELS ---------------- */
async function loadIncidents() {
  const wsId = state.currentWorkspaceId;
  const [incRes, chRes] = await Promise.all([
    api(`/api/workspaces/${wsId}/incidents`),
    api(`/api/workspaces/${wsId}/alert-channels`),
  ]);

  const incList = $('incidents-list');
  incList.innerHTML = incRes.incidents.length ? incRes.incidents.map((inc) => {
    const stCls = inc.status === 'open' ? 'bg-rose-500/20 text-rose-300' : inc.status === 'acknowledged' ? 'bg-amber-500/20 text-amber-300' : 'bg-emerald-500/20 text-emerald-300';
    return `
      <div class="p-4 rounded-xl ha-elevated space-y-2 text-xs">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex items-center gap-2">
            <span class="font-mono font-bold text-sky-400">${escapeHtml(inc.incident_code)}</span>
            <span class="font-semibold text-sm">${escapeHtml(inc.monitor_name)}</span>
            <span class="px-2 py-0.5 rounded uppercase font-bold ${stCls}">${inc.status}</span>
          </div>
          <div class="flex gap-1.5">
            ${inc.status === 'open' ? `<button onclick="ackIncident(${inc.id})" class="px-2.5 py-1 rounded bg-amber-500/20 text-amber-300 hover:bg-amber-500/30 font-semibold">Acknowledge</button>` : ''}
            ${inc.status !== 'resolved' ? `<button onclick="resolveIncident(${inc.id})" class="px-2.5 py-1 rounded bg-emerald-500/20 text-emerald-300 hover:bg-emerald-500/30 font-semibold">Resolve</button>` : ''}
          </div>
        </div>
        <div class="text-rose-300">${escapeHtml(inc.failure_summary || '')}</div>
        ${inc.root_cause_note ? `<div class="p-2 rounded bg-slate-900/60 text-slate-300"><strong>RCA Note:</strong> ${escapeHtml(inc.root_cause_note)}</div>` : ''}
        <div class="text-[11px] text-slate-400 flex flex-wrap gap-4">
          <span>Started: ${escapeHtml(inc.started_at)}</span>
          ${inc.acknowledged_at ? `<span>Ack: ${escapeHtml(inc.acknowledged_at)} (${escapeHtml(inc.acknowledged_by_name || '')})</span>` : ''}
          ${inc.resolved_at ? `<span>Resolved: ${escapeHtml(inc.resolved_at)}</span>` : ''}
        </div>
        ${inc.alerts && inc.alerts.length ? `
          <div class="pt-1.5 border-t border-slate-800/70 text-[11px] text-slate-400">
            Alerts: ${inc.alerts.map((a) => `<span class="mr-2 font-mono">[${a.channel_type}: ${a.delivery_status}]</span>`).join('')}
          </div>
        ` : ''}
      </div>
    `;
  }).join('') : `<div class="text-xs text-slate-500">No incidents recorded in this workspace.</div>`;

  const chList = $('alert-channels-list');
  chList.innerHTML = chRes.channels.map((c) => `
    <div class="p-3 rounded-lg ha-elevated flex items-center justify-between gap-2">
      <div class="min-w-0">
        <div class="font-semibold truncate">${escapeHtml(c.name)}</div>
        <div class="text-[11px] uppercase text-sky-400 font-mono">${escapeHtml(c.channel_type)}</div>
      </div>
      <div class="flex gap-1.5 shrink-0">
        <button onclick="testChannel(${c.id})" class="px-2 py-1 rounded bg-sky-500/20 text-sky-300">Test</button>
        <button onclick="deleteChannel(${c.id})" class="px-2 py-1 rounded bg-rose-500/20 text-rose-300">&times;</button>
      </div>
    </div>
  `).join('') || `<div class="text-slate-500">No channels configured.</div>`;
}

window.ackIncident = async (id) => {
  const note = prompt('Optional acknowledgement note:');
  await api(`/api/workspaces/${state.currentWorkspaceId}/incidents/${id}/acknowledge`, { method: 'POST', body: JSON.stringify({ root_cause_note: note || '' }) });
  loadIncidents();
  toast('Incident acknowledged', 'success');
};

window.resolveIncident = async (id) => {
  const note = prompt('Enter Root-Cause Analysis (RCA) note:');
  if (note === null) return;
  await api(`/api/workspaces/${state.currentWorkspaceId}/incidents/${id}/resolve`, { method: 'POST', body: JSON.stringify({ root_cause_note: note }) });
  loadIncidents();
  toast('Incident resolved & recovery notification dispatched', 'success');
};

window.testChannel = async (id) => {
  try {
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/alert-channels/${id}/test`, { method: 'POST' });
    toast(res.ok ? `Test delivered: ${res.message}` : `Delivery result: ${res.message}`, res.ok ? 'success' : 'warn');
  } catch (err) { toast(err.message, 'error'); }
};

window.deleteChannel = async (id) => {
  await api(`/api/workspaces/${state.currentWorkspaceId}/alert-channels/${id}`, { method: 'DELETE' });
  loadIncidents();
};

function openChannelModal(ch) {
  openModal('Configure Alert Channel', `
    <div class="space-y-3">
      <input id="ch-name" class="ha-input w-full" placeholder="Channel Name (e.g. DevOps Slack)">
      <select id="ch-type" class="ha-input w-full">
        <option value="slack">Slack Incoming Webhook</option>
        <option value="smtp">Email (PHPMailer SMTP)</option>
        <option value="telegram">Telegram Bot API</option>
        <option value="teams">Microsoft Teams Webhook</option>
        <option value="discord">Discord Webhook</option>
        <option value="webhook">Generic JSON HTTP Webhook</option>
      </select>
      <div id="ch-fields" class="space-y-2"></div>
      <button id="btn-save-ch" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Save Channel</button>
    </div>
  `);
  const renderFields = () => {
    const t = $('ch-type').value;
    if (t === 'smtp') {
      $('ch-fields').innerHTML = `<input id="cf-to" class="ha-input w-full" placeholder="Recipient Email(s) comma-separated">`;
    } else if (t === 'telegram') {
      $('ch-fields').innerHTML = `<input id="cf-bot" class="ha-input w-full font-mono" placeholder="Bot Token"><input id="cf-chat" class="ha-input w-full font-mono" placeholder="Chat ID">`;
    } else {
      $('ch-fields').innerHTML = `<input id="cf-url" class="ha-input w-full font-mono" placeholder="Webhook URL (https://...)"><input id="cf-sec" class="ha-input w-full font-mono" placeholder="Optional HMAC Secret">`;
    }
  };
  $('ch-type').onchange = renderFields;
  renderFields();

  $('btn-save-ch').onclick = async () => {
    const t = $('ch-type').value;
    let cfg = {};
    if (t === 'smtp') cfg = { to_email: $('cf-to').value };
    else if (t === 'telegram') cfg = { bot_token: $('cf-bot').value, chat_id: $('cf-chat').value };
    else cfg = { webhook_url: $('cf-url').value, secret: $('cf-sec')?.value || '' };
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/alert-channels`, {
        method: 'POST',
        body: JSON.stringify({ name: $('ch-name').value, channel_type: t, config: cfg }),
      });
      closeModal();
      loadIncidents();
      toast('Alert channel saved (encrypted AES-256)', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

/* ---------------- ENVIRONMENTS ---------------- */
async function loadEnvironments() {
  const res = await api(`/api/workspaces/${state.currentWorkspaceId}/environments`);
  state.environments = res.environments || [];
  $('environments-list').innerHTML = state.environments.map((e) => `
    <div class="ha-surface rounded-xl p-5 space-y-3 text-xs">
      <div class="flex items-center justify-between">
        <div class="flex items-center gap-2">
          <h4 class="font-bold text-sm">${escapeHtml(e.name)}</h4>
          ${e.is_default ? '<span class="px-2 py-0.5 rounded bg-sky-500/20 text-sky-300 text-[10px]">DEFAULT</span>' : ''}
        </div>
        <button onclick='openEnvModal(${JSON.stringify(e).replace(/'/g, "&#39;")})' class="px-3 py-1 rounded ha-elevated hover:border-sky-500/40">Edit Variables</button>
      </div>
      <div class="space-y-1 font-mono">
        ${e.variables.map((v) => `
          <div class="flex justify-between py-1 border-b border-slate-800/50">
            <span class="text-sky-400">{{${escapeHtml(v.key)}}}</span>
            <span class="text-slate-300 truncate max-w-[60%]">${v.secret ? '•••••••• (AES-256)' : escapeHtml(v.value)}</span>
          </div>
        `).join('') || '<span class="text-slate-500">No variables defined.</span>'}
      </div>
    </div>
  `).join('');
}

window.openEnvModal = function (env) {
  openModal(env ? `Edit Environment: ${env.name}` : 'Create Environment', `
    <div class="space-y-3">
      <div class="flex gap-3 items-center">
        <input id="env-name" class="ha-input flex-1" placeholder="Environment Name (Dev / Staging / UAT / Production)" value="${escapeHtml(env?.name || '')}">
        <label class="flex items-center gap-1.5"><input type="checkbox" id="env-def" ${env?.is_default ? 'checked' : ''}> Default</label>
      </div>
      <div id="env-vars-rows" class="space-y-2"></div>
      <button type="button" id="btn-add-env-var" class="text-sky-400 hover:underline">+ Add Variable</button>
      <div><button id="btn-save-env" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Save (AES-256 Encrypted)</button></div>
    </div>
  `);
  const addVar = (v = {}) => {
    const r = document.createElement('div');
    r.className = 'flex gap-2 items-center';
    r.innerHTML = `
      <input class="ha-input flex-1 font-mono ev-k" placeholder="key" value="${escapeHtml(v.key || '')}">
      <input class="ha-input flex-1 font-mono ev-v" placeholder="value" value="${escapeHtml(v.value || '')}">
      <label class="flex items-center gap-1 text-[11px]"><input type="checkbox" class="ev-s" ${v.secret ? 'checked' : ''}> Secret</label>
      <button type="button" onclick="this.parentElement.remove()" class="text-rose-400 px-1.5">&times;</button>
    `;
    $('env-vars-rows').appendChild(r);
  };
  (env?.variables?.length ? env.variables : [{}]).forEach(addVar);
  $('btn-add-env-var').onclick = () => addVar({});
  $('btn-save-env').onclick = async () => {
    const variables = Array.from($('env-vars-rows').children).map((r) => ({
      key: r.querySelector('.ev-k').value.trim(),
      value: r.querySelector('.ev-v').value,
      secret: r.querySelector('.ev-s').checked,
    })).filter((x) => x.key !== '');
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/environments`, {
        method: 'POST',
        body: JSON.stringify({ id: env?.id || 0, name: $('env-name').value, is_default: $('env-def').checked, variables }),
      });
      closeModal();
      loadEnvironments();
      toast('Environment encrypted and saved', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
};

/* ---------------- STATUS PAGES & SLA REPORTS ---------------- */
async function loadReportsView() {
  const wsId = state.currentWorkspaceId;
  const days = $('sla-days-select').value;
  const [spRes, slaRes] = await Promise.all([
    api(`/api/workspaces/${wsId}/status-pages`),
    api(`/api/workspaces/${wsId}/reports/sla?days=${days}`),
  ]);

  $('status-pages-list').innerHTML = spRes.status_pages.map((p) => `
    <div class="ha-elevated rounded-xl p-4 flex items-center justify-between">
      <div>
        <div class="font-semibold text-sm">${escapeHtml(p.title)}</div>
        <div class="text-slate-400 mt-0.5">${p.is_public ? 'Public' : 'Internal Only'} &bull; /status/${escapeHtml(p.slug)}</div>
      </div>
      <a href="/status/${escapeHtml(p.slug)}" target="_blank" class="px-3 py-1.5 rounded-lg bg-sky-500/20 text-sky-300 font-semibold">Open Board &nearr;</a>
    </div>
  `).join('') || `<div class="text-slate-500">No status pages created yet.</div>`;

  $('sla-report-body').innerHTML = slaRes.sla.monitors.map((m) => `
    <tr>
      <td class="py-2.5 pr-3 font-medium">${escapeHtml(m.name)}</td>
      <td class="py-2.5 pr-3 uppercase font-bold ${m.current_status === 'up' ? 'text-emerald-400' : 'text-rose-400'}">${m.current_status}</td>
      <td class="py-2.5 pr-3 font-mono">${m.total_checks} (${m.failed_checks} fail)</td>
      <td class="py-2.5 pr-3 font-bold text-sky-400">${m.uptime_pct}%</td>
      <td class="py-2.5 pr-3 font-mono">${m.p50_ms} / ${m.p95_ms} / ${m.p99_ms}</td>
      <td class="py-2.5 pr-3 font-mono">${m.mttd_sec}s / ${m.mttr_sec}s</td>
    </tr>
  `).join('');
}

function openStatusPageModal() {
  openModal('Create Branded Status Page', `
    <div class="space-y-3">
      <input id="sp-title" class="ha-input w-full" placeholder="Status Page Title">
      <input id="sp-slug" class="ha-input w-full font-mono" placeholder="URL Slug (e.g. abdm-status)">
      <textarea id="sp-desc" class="ha-input w-full" placeholder="Description"></textarea>
      <label class="flex items-center gap-2"><input type="checkbox" id="sp-pub" checked> Publicly accessible without login</label>
      <button id="btn-save-sp" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Create Status Page</button>
    </div>
  `);
  $('btn-save-sp').onclick = async () => {
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/status-pages`, {
        method: 'POST',
        body: JSON.stringify({ title: $('sp-title').value, slug: $('sp-slug').value, description: $('sp-desc').value, is_public: $('sp-pub').checked }),
      });
      closeModal();
      loadReportsView();
      toast('Status page created', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
}

/* ---------------- ADMIN & SECURITY ---------------- */
async function loadAdminView() {
  const [uRes, sRes, aRes] = await Promise.all([
    api('/api/admin/users'),
    api('/api/admin/settings'),
    api('/api/admin/audit-logs'),
  ]);

  $('admin-users-list').innerHTML = uRes.users.map((u) => `
    <div class="p-2.5 rounded-lg ha-elevated flex items-center justify-between">
      <div>
        <div class="font-semibold">${escapeHtml(u.name)} <span class="text-sky-400 font-mono">[${u.role}]</span></div>
        <div class="text-slate-400">${escapeHtml(u.email)} &bull; 2FA: ${u.two_factor_enabled ? 'ON' : 'OFF'}</div>
      </div>
      <button onclick='openUserModal(${JSON.stringify(u).replace(/'/g, "&#39;")})' class="px-2.5 py-1 rounded bg-slate-800 hover:bg-slate-700">Edit</button>
    </div>
  `).join('');

  const s = sRes.settings || {};
  $('adm-smtp-host').value = s.smtp_config?.host || '';
  $('adm-smtp-port').value = s.smtp_config?.port || 587;
  $('adm-smtp-user').value = s.smtp_config?.username || '';
  $('adm-smtp-pass').value = s.smtp_config?.password || '';
  $('adm-smtp-from').value = s.smtp_config?.from_email || '';
  $('adm-ret-raw').value = s.retention_policy?.raw_snippet_days || 30;
  $('adm-ret-metrics').value = s.retention_policy?.metrics_days || 365;
  $('adm-ssrf-allowlist').value = s.ssrf_allowlist || '';
  if ($('adm-ai-provider')) {
    $('adm-ai-provider').value = s.ai_config?.provider || '';
    $('adm-ai-model').value = s.ai_config?.model || '';
    $('adm-ai-baseurl').value = s.ai_config?.base_url || '';
    $('adm-ai-apikey').value = '';
    $('adm-ai-key-status').textContent = s.ai_config?.has_api_key
      ? `Stored API key: ${s.ai_config.masked_key} (AES-256 encrypted)`
      : 'No AI key stored in DB (uses server env vars if configured)';
  }

  $('admin-audit-body').innerHTML = aRes.audit_logs.map((a) => `
    <tr>
      <td class="py-1.5 pr-3 font-mono text-slate-400">${escapeHtml(a.created_at)}</td>
      <td class="py-1.5 pr-3">${escapeHtml(a.user_email || 'system')}</td>
      <td class="py-1.5 pr-3 font-mono text-sky-400">${escapeHtml(a.action)}</td>
      <td class="py-1.5 pr-3">${escapeHtml(a.entity_type)} #${escapeHtml(a.entity_id || '')}</td>
      <td class="py-1.5 text-slate-400 font-mono">${escapeHtml(a.ip_address || '')}</td>
    </tr>
  `).join('');
}

window.openUserModal = function (u) {
  openModal(u ? 'Edit User' : 'Create User', `
    <div class="space-y-3">
      <input id="au-name" class="ha-input w-full" placeholder="Full Name" value="${escapeHtml(u?.name || '')}">
      <input id="au-email" class="ha-input w-full" placeholder="Email" value="${escapeHtml(u?.email || '')}">
      <select id="au-role" class="ha-input w-full">
        <option value="super_admin">Super Admin</option><option value="developer">Developer / Architect</option>
        <option value="qa_engineer">QA / Test Engineer</option><option value="devops_sre">DevOps / SRE</option>
        <option value="viewer">Viewer / Stakeholder</option>
      </select>
      <input id="au-pass" type="password" class="ha-input w-full" placeholder="${u ? 'Leave blank to keep current password' : 'Password (min 8 chars)'}">
      <button id="btn-save-au" class="px-4 py-2 rounded-lg bg-sky-500 text-slate-950 font-semibold">Save User</button>
    </div>
  `);
  if (u?.role) $('au-role').value = u.role;
  $('btn-save-au').onclick = async () => {
    try {
      await api('/api/admin/users', {
        method: 'POST',
        body: JSON.stringify({ id: u?.id || 0, name: $('au-name').value, email: $('au-email').value, role: $('au-role').value, status: 'active', password: $('au-pass').value }),
      });
      closeModal();
      loadAdminView();
      toast('User saved', 'success');
    } catch (err) { toast(err.message, 'error'); }
  };
};

async function fetchAdminAiModels() {
  const wrap = $('adm-ai-models-list');
  wrap.classList.remove('hidden');
  wrap.innerHTML = '<span class="text-[11px] text-slate-400">Querying provider /models...</span>';
  try {
    const res = await api('/api/admin/ai/models');
    if (!res.models || !res.models.length) {
      wrap.innerHTML = '<span class="text-[11px] text-amber-300">No models returned. Save your provider &amp; API key first.</span>';
      return;
    }
    wrap.innerHTML = res.models.map((m) => `
      <button type="button" onclick="$('adm-ai-model').value='${escapeHtml(m)}'" class="px-2 py-0.5 rounded bg-slate-800 hover:bg-sky-500/20 text-[10px] font-mono text-sky-300 border border-slate-700 cursor-pointer">${escapeHtml(m)}</button>
    `).join('');
  } catch (err) {
    wrap.innerHTML = `<span class="text-[11px] text-rose-400">${escapeHtml(err.message)}</span>`;
  }
}

async function saveAdminSettings() {
  try {
    await api('/api/admin/settings', {
      method: 'POST',
      body: JSON.stringify({
        smtp_config: {
          host: $('adm-smtp-host').value,
          port: Number($('adm-smtp-port').value),
          encryption: 'tls',
          username: $('adm-smtp-user').value,
          password: $('adm-smtp-pass').value,
          from_email: $('adm-smtp-from').value,
        },
        retention_policy: {
          raw_snippet_days: Number($('adm-ret-raw').value),
          metrics_days: Number($('adm-ret-metrics').value),
        },
        ssrf_allowlist: $('adm-ssrf-allowlist').value,
        ai_config: {
          provider: $('adm-ai-provider')?.value || '',
          model: $('adm-ai-model')?.value || '',
          base_url: $('adm-ai-baseurl')?.value || '',
          api_key: $('adm-ai-apikey')?.value || '',
        },
      }),
    });
    if ($('adm-ai-apikey')) $('adm-ai-apikey').value = '';
    toast('Global settings saved', 'success');
    if (state.ai.open) loadAiAssistant();
  } catch (err) { toast(err.message, 'error'); }
}

/* ---------------- PLATFORM GUIDE & INTERACTIVE TOUR ---------------- */
state.guideCategory = 'all';
state.tourStep = 0;

const GUIDE_MODULES = [
  {
    id: 'dashboard',
    category: 'monitoring',
    view: 'dashboard',
    title: 'Real-Time Observability Dashboard',
    btnLabel: 'Open Dashboard',
    badge: 'All Roles',
    summary: 'Track live uptime %, P50/P95/P99 latency percentiles, network timing phases, and recent assertion failures.',
    steps: [
      'Select your workspace in the top-left dropdown.',
      'Check the 6 KPI cards (Monitors Up, Down, Degraded/Paused, 24h Uptime, P50/P95, and P99).',
      'Inspect DNS, Connect, TLS, TTFB, and Download bars in the latency chart.',
      'Review the Failure & Assertion Breach table at the bottom to diagnose errors.',
    ],
  },
  {
    id: 'workbench',
    category: 'testing',
    view: 'workbench',
    title: 'Interactive API Testing Workbench',
    btnLabel: 'Open Workbench',
    badge: 'Dev / QA / Admin',
    summary: 'Test REST & GraphQL APIs, import Postman v2.1 or OpenAPI 3.0 collections, and promote endpoints to monitors.',
    steps: [
      'Click an existing endpoint in Collections or click + Col / Import.',
      'Pick an Environment (e.g., Env: Dev) so {{base_url}} resolves automatically.',
      'Configure Query Params, Headers, Auth Helper (Bearer, Basic, API Key, OAuth2), Body, and Assertions.',
      'Click Send to inspect status, timings, and assertion PASS/FAIL badges, then Save or Promote to Monitor.',
    ],
  },
  {
    id: 'flows',
    category: 'testing',
    view: 'flows',
    title: 'Chained API Test Flows (Multi-Step)',
    btnLabel: 'Open Chained Flows',
    badge: 'Dev / QA / Admin',
    summary: 'Run multi-step regression workflows where Step N extracts JSONPath tokens for Step N+1.',
    steps: [
      'Click + New Chained Flow or Edit an existing flow.',
      'Extract values from responses via JSONPath (e.g., $.access_token -> {{access_token}}).',
      'Click Run Flow to execute steps sequentially and inspect per-step status.',
      'Use Export next to any historical run to download the execution summary.',
    ],
  },
  {
    id: 'monitors',
    category: 'monitoring',
    view: 'monitors',
    title: 'Synthetic Monitors & Maintenance',
    btnLabel: 'Open Monitors',
    badge: 'Dev / QA / SRE / Admin',
    summary: 'Schedule automated HTTP/GraphQL probes with SSL expiry tracking and maintenance alert suppression.',
    steps: [
      'Click + Create Monitor to configure URL, HTTP method, check interval, and SLA assertions.',
      'Use Run for an immediate ad-hoc check, Logs for historical telemetry, or Pause/Resume anytime.',
      'Click + Maintenance Window to suppress alerts during planned deployments.',
    ],
  },
  {
    id: 'incidents',
    category: 'monitoring',
    view: 'incidents',
    title: 'Incidents & Notification Gateways',
    btnLabel: 'Open Incidents',
    badge: 'SRE / Dev / Admin',
    summary: 'Manage Open -> Acknowledged -> Resolved incidents with RCA notes and SMTP/Slack alert channels.',
    steps: [
      'Click Acknowledge on an open incident to mark active investigation.',
      'Click Resolve and add a Root Cause Analysis (RCA) note once recovered.',
      'In Notification Gateways, click + Add Channel for Email (SMTP) or Slack, then click Test.',
    ],
  },
  {
    id: 'environments',
    category: 'config',
    view: 'environments',
    title: 'AES-256 Encrypted Environments',
    btnLabel: 'Open Environments',
    badge: 'Dev / Admin',
    summary: 'Store stage-specific URLs and AES-256-GCM encrypted API secrets as reusable {{variables}}.',
    steps: [
      'Click + New Environment (e.g., Dev, Staging, UAT, Production) or Edit Variables.',
      'Mark sensitive keys as secrets so they are encrypted at rest with AES-256-GCM.',
      'Reference variables anywhere with {{variable_name}} syntax.',
    ],
  },
  {
    id: 'reports',
    category: 'config',
    view: 'reports',
    title: 'Branded Status Pages & SLA Reports',
    btnLabel: 'Open Reports',
    badge: 'All Roles',
    summary: 'Share public/internal 30-day uptime boards and export SLA compliance reports in CSV or PDF.',
    steps: [
      'Click + Create Status Page to publish selected monitors at /status/{slug}.',
      'Click Open Board to view the live 30-day component uptime bars.',
      'Choose 7, 30, or 90 days and click Download CSV or Download PDF (Dompdf).',
    ],
  },
  {
    id: 'security_2fa',
    category: 'security',
    action: 'openSecurity',
    title: 'Account Security & TOTP 2FA',
    btnLabel: 'Open 2FA Settings',
    badge: 'All Roles',
    summary: 'Protect your login with RFC 6238 TOTP Two-Factor Authentication using Google Authenticator or Authy.',
    steps: [
      'Click the Lock icon in the bottom-left sidebar footer.',
      'Click Setup 2FA to generate your TOTP secret key.',
      'Scan or enter the secret in your authenticator app and verify with a 6-digit code.',
    ],
  },
  {
    id: 'admin',
    category: 'security',
    view: 'admin',
    roleRequired: 'super_admin',
    title: 'Admin & Security Governance',
    btnLabel: 'Open Admin',
    badge: 'Super Admin Only',
    summary: 'Manage RBAC users, SMTP settings, data retention, SSRF allowlists, workers, and immutable audit logs.',
    steps: [
      'Use RBAC Users & Roles (+ Add User / Edit) to assign least-privilege access.',
      'Configure SMTP Host/Port/From Email and Raw/Metrics retention policies.',
      'Manage the SSRF Allowlist (private IPs/CIDRs are blocked unless explicitly listed here).',
      'Trigger Run Monitor Worker Now, Run Cleanup Job, or inspect the Audit Log.',
    ],
  },
];

const GUIDE_CHECKLIST_ITEMS = [
  { id: 'chk_workspace', label: 'Select or create a Project Workspace in the sidebar', view: 'dashboard' },
  { id: 'chk_env', label: 'Review {{base_url}} & secrets in Environments', view: 'environments' },
  { id: 'chk_workbench', label: 'Send a test request in API Workbench', view: 'workbench' },
  { id: 'chk_flow', label: 'Run a multi-step Chained Flow', view: 'flows' },
  { id: 'chk_monitor', label: 'Inspect Synthetic Monitors & run a live check', view: 'monitors' },
  { id: 'chk_report', label: 'Open a Status Board or export an SLA CSV/PDF report', view: 'reports' },
  { id: 'chk_2fa', label: 'Review your Account Security / TOTP 2FA setup', action: 'openSecurity' },
];

function checklistStorageKey() {
  return `ha_guide_checklist_${state.user?.id || 'anon'}`;
}

function tourStorageKey() {
  return `ha_tour_dismissed_${state.user?.id || 'anon'}`;
}

function getChecklistState() {
  try {
    return JSON.parse(localStorage.getItem(checklistStorageKey()) || '{}');
  } catch (e) {
    return {};
  }
}

function toggleChecklistItem(id) {
  const cur = getChecklistState();
  cur[id] = !cur[id];
  localStorage.setItem(checklistStorageKey(), JSON.stringify(cur));
  renderGuideChecklist();
}

function resetGuideChecklist() {
  localStorage.removeItem(checklistStorageKey());
  renderGuideChecklist();
  toast('Onboarding checklist reset', 'info');
}

function loadGuideView() {
  const roleLabel = (state.user?.role || 'user').replace('_', ' ').toUpperCase();
  $('guide-welcome-title').textContent = `Welcome, ${state.user?.name || 'User'} — Role: ${roleLabel}`;
  renderGuideChecklist();
  renderGuideModules();
  renderGuideReferences();
  if (window.lucide) lucide.createIcons();
}

function renderGuideChecklist() {
  const saved = getChecklistState();
  const doneCount = GUIDE_CHECKLIST_ITEMS.filter((item) => !!saved[item.id]).length;
  const total = GUIDE_CHECKLIST_ITEMS.length;
  const pct = total ? Math.round((doneCount / total) * 100) : 0;
  $('guide-progress-badge').textContent = `${doneCount}/${total}`;
  $('guide-progress-bar').style.width = `${pct}%`;

  $('guide-checklist').innerHTML = GUIDE_CHECKLIST_ITEMS.map((item) => {
    const checked = !!saved[item.id];
    return `
      <div class="p-2.5 rounded-lg ha-elevated flex items-center justify-between gap-2">
        <label class="flex items-start gap-2.5 cursor-pointer flex-1 min-w-0">
          <input type="checkbox" ${checked ? 'checked' : ''} onchange="window._toggleGuideCheck('${item.id}')" class="mt-0.5 rounded border-slate-600 bg-slate-900 shrink-0">
          <span class="${checked ? 'line-through text-slate-500' : 'text-slate-200'} leading-snug">${escapeHtml(item.label)}</span>
        </label>
        <button onclick="window._guideJump('${item.view || ''}', '${item.action || ''}')" class="px-2 py-1 rounded bg-slate-800 hover:bg-slate-700 text-[11px] text-sky-400 shrink-0">Open</button>
      </div>
    `;
  }).join('');
}

function renderGuideModules() {
  const q = ($('guide-search')?.value || '').trim().toLowerCase();
  const cat = state.guideCategory || 'all';
  const role = state.user?.role || '';

  const filtered = GUIDE_MODULES.filter((m) => {
    if (m.roleRequired && m.roleRequired !== role) return false;
    if (cat !== 'all' && m.category !== cat) return false;
    if (!q) return true;
    const hay = `${m.title} ${m.summary} ${m.badge} ${m.steps.join(' ')}`.toLowerCase();
    return hay.includes(q);
  });

  if (!filtered.length) {
    $('guide-modules-grid').innerHTML = '<div class="col-span-2 p-6 text-center text-xs text-slate-400 ha-elevated rounded-xl">No guide sections match your filter. Try clearing the search box.</div>';
    return;
  }

  $('guide-modules-grid').innerHTML = filtered.map((m) => `
    <div class="p-4 rounded-xl ha-elevated flex flex-col justify-between gap-3">
      <div class="space-y-2">
        <div class="flex items-start justify-between gap-2">
          <h5 class="text-xs font-bold text-white">${escapeHtml(m.title)}</h5>
          <span class="px-2 py-0.5 rounded bg-sky-500/15 text-sky-300 text-[10px] font-semibold shrink-0">${escapeHtml(m.badge)}</span>
        </div>
        <p class="text-[11px] text-slate-400">${escapeHtml(m.summary)}</p>
        <ol class="list-decimal list-inside space-y-1 text-[11px] text-slate-300 pt-1">
          ${m.steps.map((s) => `<li>${escapeHtml(s)}</li>`).join('')}
        </ol>
      </div>
      <div class="pt-2 border-t border-slate-800/70 flex justify-end">
        <button onclick="window._guideJump('${m.view || ''}', '${m.action || ''}')" class="px-3 py-1.5 rounded-lg bg-sky-500/15 hover:bg-sky-500/25 text-sky-400 border border-sky-500/30 text-[11px] font-semibold">
          ${escapeHtml(m.btnLabel || 'Open')} &rarr;
        </button>
      </div>
    </div>
  `).join('');
}

function renderGuideReferences() {
  $('guide-cheatsheet').innerHTML = `
    <div class="p-3 rounded-lg ha-elevated space-y-1">
      <div class="font-semibold text-sky-400 font-mono">{{base_url}} / {{api_key}} / {{access_token}}</div>
      <div class="text-slate-400">Use double-curly braces in URLs, Headers, Auth fields, and JSON/GraphQL bodies. Values resolve from the active Environment or earlier Chained Flow step extractions.</div>
    </div>
    <div class="p-3 rounded-lg ha-elevated space-y-1">
      <div class="font-semibold text-emerald-400 font-mono">JSONPath Assertions (e.g. $.status, $.data.clinicStatus.healthy)</div>
      <div class="text-slate-400">Combine <code class="text-sky-400">status_code</code>, <code class="text-sky-400">latency_sla</code>, <code class="text-sky-400">json_path</code>, and <code class="text-sky-400">header</code> assertions in both Workbench and Synthetic Monitors.</div>
    </div>
    <div class="p-3 rounded-lg ha-elevated space-y-1">
      <div class="font-semibold text-amber-300 font-mono">SSRF Protection (SsrfGuard)</div>
      <div class="text-slate-400">Private/internal IP ranges are blocked by default. Super Admins can allowlist local test targets (like <code class="text-sky-400">127.0.0.1</code>) under Admin &amp; Security.</div>
    </div>
  `;

  $('guide-rbac-matrix').innerHTML = `
    <table class="w-full text-left text-[11px]">
      <thead class="text-slate-400 border-b border-slate-800">
        <tr><th class="py-1.5 pr-3">Role</th><th class="py-1.5 pr-3">Testing &amp; Flows</th><th class="py-1.5 pr-3">Monitors &amp; Incidents</th><th class="py-1.5">Admin &amp; Reports</th></tr>
      </thead>
      <tbody class="divide-y divide-slate-800/60 text-slate-300">
        <tr><td class="py-1.5 pr-3 font-semibold text-sky-400">Super Admin</td><td class="py-1.5 pr-3">Full access</td><td class="py-1.5 pr-3">Full access</td><td class="py-1.5">Users, Settings, Audit, Reports</td></tr>
        <tr><td class="py-1.5 pr-3 font-semibold">Developer</td><td class="py-1.5 pr-3">Workspaces, Env, Workbench, Flows</td><td class="py-1.5 pr-3">Monitors &amp; Alerts</td><td class="py-1.5">Status Pages &amp; Reports</td></tr>
        <tr><td class="py-1.5 pr-3 font-semibold">QA Engineer</td><td class="py-1.5 pr-3">Collections, Workbench, Flows</td><td class="py-1.5 pr-3">Monitors (Manage/View)</td><td class="py-1.5">SLA Reports</td></tr>
        <tr><td class="py-1.5 pr-3 font-semibold">DevOps / SRE</td><td class="py-1.5 pr-3">View Workspaces</td><td class="py-1.5 pr-3">Monitors, Incidents, Alerts, Maintenance</td><td class="py-1.5">Status Pages &amp; Reports</td></tr>
        <tr><td class="py-1.5 pr-3 font-semibold text-slate-400">Viewer</td><td class="py-1.5 pr-3">Read-only</td><td class="py-1.5 pr-3">View Monitors &amp; Incidents</td><td class="py-1.5">View Status &amp; Export SLA</td></tr>
      </tbody>
    </table>
  `;
}

window._toggleGuideCheck = toggleChecklistItem;
window._guideJump = function (view, action) {
  if (action === 'openSecurity') {
    openSecurityModal();
    return;
  }
  if (view) switchView(view);
};

function getTourSteps() {
  const steps = [
    {
      view: 'dashboard',
      nav: 'dashboard',
      title: 'Observability Dashboard',
      desc: 'Monitor real-time uptime %, P50/P95/P99 latency percentiles, network timing breakdowns (DNS, TCP, TLS, TTFB, Download), and recent assertion breaches.',
      tip: 'Tip: Use the Workspace selector in the top-left sidebar to switch projects or create a new workspace.',
    },
    {
      view: 'workbench',
      nav: 'workbench',
      title: 'Interactive API Workbench',
      desc: 'Send REST or GraphQL requests, import Postman v2.1 / OpenAPI 3.0 collections, test Auth Helpers, and add assertions before clicking Promote to Monitor.',
      tip: 'Tip: Select Env: Dev in the top bar of Workbench to resolve {{base_url}} automatically.',
    },
    {
      view: 'flows',
      nav: 'flows',
      title: 'Multi-Step Chained Flows',
      desc: 'Chain dependent API calls by extracting tokens or IDs with JSONPath from Step 1 and passing them into Step 2 via {{access_token}}.',
      tip: 'Tip: Click Run Flow on any flow card to execute and export step-by-step regression results.',
    },
    {
      view: 'monitors',
      nav: 'monitors',
      title: 'Synthetic Monitors & Maintenance',
      desc: 'Schedule recurring probes executed concurrently with PHP curl_multi_*, inspect SSL certificate expiry, and schedule Maintenance Windows.',
      tip: 'Tip: Click Run on any monitor row to verify health immediately without waiting for the next 60s tick.',
    },
    {
      view: 'incidents',
      nav: 'incidents',
      title: 'Incidents & Notification Gateways',
      desc: 'Track incidents from Open -> Acknowledge -> Resolved with Root Cause Analysis notes, and configure Email (SMTP) or Slack alert channels.',
      tip: 'Tip: Use the Test button on any Notification Gateway card to verify alert delivery.',
    },
    {
      view: 'environments',
      nav: 'environments',
      title: 'AES-256 Encrypted Environments',
      desc: 'Manage Dev, Staging, UAT, and Production variables. Secrets are encrypted at rest using AES-256-GCM.',
      tip: 'Tip: Reference any variable anywhere using {{variable_name}}.',
    },
    {
      view: 'reports',
      nav: 'reports',
      title: 'Status Pages & SLA Compliance Reports',
      desc: 'Publish branded public/internal status boards with 30-day uptime bars and export SLA reports (MTTD, MTTR, P50/P95/P99) as CSV or PDF.',
      tip: 'Tip: Click Open Board on a status page card to preview the public stakeholder view.',
    },
    {
      view: 'guide',
      nav: 'guide',
      title: 'Platform Guide & Checklist',
      desc: 'Come back to Platform Guide anytime (or click Guide / Guided Tour in the top bar) for step-by-step instructions, variable cheat sheets, and your onboarding checklist.',
      tip: 'Tip: Click the Lock icon in the bottom-left sidebar footer to set up TOTP Two-Factor Authentication.',
    },
  ];
  if (state.user?.role === 'super_admin') {
    steps.splice(7, 0, {
      view: 'admin',
      nav: 'admin',
      title: 'Admin & Security Governance',
      desc: 'Manage RBAC users, global SMTP & retention settings, SSRF allowlists, manual worker/cleanup triggers, and the immutable audit log.',
      tip: 'Tip: Add internal hosts like 127.0.0.1 to the SSRF Allowlist only when intentionally testing local mock endpoints.',
    });
  }
  return steps;
}

function clearTourHighlight() {
  document.querySelectorAll('.ha-tour-highlight').forEach((el) => el.classList.remove('ha-tour-highlight'));
}

function renderTourStep(idx) {
  const steps = getTourSteps();
  state.tourStep = Math.max(0, Math.min(idx, steps.length - 1));
  const step = steps[state.tourStep];
  clearTourHighlight();
  switchView(step.view);

  const navBtn = document.querySelector(`.nav-item[data-view="${step.nav}"]`);
  if (navBtn) navBtn.classList.add('ha-tour-highlight');

  $('tour-step-badge').textContent = `Step ${state.tourStep + 1} of ${steps.length}`;
  $('tour-step-title').textContent = step.title;
  $('tour-step-desc').textContent = step.desc;
  $('tour-step-tip').textContent = step.tip;
  $('tour-prev').disabled = state.tourStep === 0;
  $('tour-prev').classList.toggle('opacity-40', state.tourStep === 0);
  $('tour-next').textContent = state.tourStep === steps.length - 1 ? 'Finish Tour' : 'Next';
  $('tour-dont-show').checked = !!localStorage.getItem(tourStorageKey());
  $('tour-widget').classList.remove('hidden');
  if (window.lucide) lucide.createIcons();
}

function startTour(stepIdx = 0) {
  renderTourStep(stepIdx);
}

function closeTour(markSeen = false) {
  clearTourHighlight();
  $('tour-widget').classList.add('hidden');
  if (markSeen && state.user) {
    localStorage.setItem(tourStorageKey(), '1');
  }
}

/* ---------------- HEALTHALPHA AI ASSISTANT ---------------- */
function toggleAiAssistantPanel(forceOpen = null) {
  const next = forceOpen === null ? !state.ai.open : !!forceOpen;
  state.ai.open = next;
  const colTree = $('wb-collections-col');
  const mainCol = $('wb-main-col');
  const panel = $('wb-ai-panel');

  if (next) {
    colTree.className = 'lg:col-span-3 ha-surface rounded-xl p-4 flex flex-col max-h-[780px]';
    mainCol.className = 'lg:col-span-5 space-y-4';
    panel.classList.remove('hidden');
    loadAiAssistant();
  } else {
    colTree.className = 'lg:col-span-3 ha-surface rounded-xl p-4 flex flex-col max-h-[780px]';
    mainCol.className = 'lg:col-span-9 space-y-4';
    panel.classList.add('hidden');
  }
  if (state.editors.reqBody) setTimeout(() => state.editors.reqBody.refresh(), 50);
  if (state.editors.respBody) setTimeout(() => state.editors.respBody.refresh(), 50);
  if (window.lucide) lucide.createIcons();
}

async function loadAiAssistant() {
  if (!state.currentWorkspaceId) return;
  try {
    const [st, conv] = await Promise.all([
      api(`/api/workspaces/${state.currentWorkspaceId}/ai/status`),
      api(`/api/workspaces/${state.currentWorkspaceId}/ai/conversations`),
    ]);
    state.ai.status = st;
    state.ai.conversationId = conv.active_conversation_id || null;
    state.ai.messages = conv.messages || [];

    const dot = $('ai-status-dot');
    const txt = $('ai-status-text');
    if (st.configured) {
      dot.className = 'w-2 h-2 rounded-full bg-emerald-400';
      txt.textContent = `${st.provider.toUpperCase()} (${st.model || 'ready'})`;
    } else {
      dot.className = 'w-2 h-2 rounded-full bg-amber-400';
      txt.textContent = 'AI provider not configured';
    }
    renderAiMessages();
  } catch (err) {
    $('ai-status-dot').className = 'w-2 h-2 rounded-full bg-rose-400';
    $('ai-status-text').textContent = 'Unavailable';
    toast(err.message, 'error');
  }
}

function formatAiText(text) {
  let safe = escapeHtml(text || '');
  safe = safe.replace(/`([^`]+)`/g, '<code class="px-1 py-0.5 rounded bg-slate-900 text-sky-300 font-mono text-[11px]">$1</code>');
  safe = safe.replace(/\*\*([^*]+)\*\*/g, '<strong class="text-white font-semibold">$1</strong>');
  return safe.replace(/\n/g, '<br>');
}

function renderToolCard(card) {
  const statusColors = {
    SUCCESS: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
    PASSED: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
    SAVED: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
    CREATED: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
    READY: 'bg-sky-500/15 text-sky-300 border-sky-500/30',
    INFO: 'bg-sky-500/15 text-sky-300 border-sky-500/30',
    FAILED: 'bg-rose-500/15 text-rose-300 border-rose-500/30',
    ERROR: 'bg-rose-500/15 text-rose-300 border-rose-500/30',
    CANCELLED: 'bg-slate-700/40 text-slate-300 border-slate-600/40',
    'REQUIRES CONFIRMATION': 'bg-amber-500/15 text-amber-300 border-amber-500/30',
  };
  const badgeCls = statusColors[card.status] || statusColors.INFO;

  if (card.kind === 'execution') {
    return `
      <div class="p-3 rounded-lg ha-elevated border border-slate-700/80 space-y-1.5 text-[11px]">
        <div class="flex items-center justify-between gap-2">
          <span class="font-bold tracking-wider text-slate-200">${escapeHtml(card.title)}</span>
          <span class="px-2 py-0.5 rounded border font-bold text-[10px] ${badgeCls}">${escapeHtml(card.status)}</span>
        </div>
        <div class="grid grid-cols-2 gap-x-2 gap-y-1 text-slate-300">
          <div><span class="text-slate-400">Endpoint:</span> ${escapeHtml(card.endpoint_name)}</div>
          <div><span class="text-slate-400">Method:</span> <span class="font-mono font-bold">${escapeHtml(card.method)}</span></div>
          <div><span class="text-slate-400">HTTP Status:</span> <span class="font-mono">${card.http_status || 'ERR'}</span></div>
          <div><span class="text-slate-400">Time:</span> <span class="font-mono">${card.total_ms} ms</span></div>
          <div class="col-span-2"><span class="text-slate-400">Auth:</span> ${escapeHtml(card.auth_label)} &mdash; ${escapeHtml(card.auth_result)}</div>
          <div class="col-span-2"><span class="text-slate-400">Assertions:</span> ${card.assertions_passed} Passed, ${card.assertions_failed} Failed</div>
        </div>
        ${card.curl_error ? `<div class="text-rose-300 font-mono">${escapeHtml(card.curl_error)}</div>` : ''}
      </div>
    `;
  }

  if (card.kind === 'confirmation') {
    const resolved = !!card._resolvedStatus;
    return `
      <div class="p-3 rounded-lg bg-amber-500/5 border border-amber-500/35 space-y-2 text-[11px]">
        <div class="flex items-center justify-between gap-2">
          <span class="font-bold text-amber-200">${escapeHtml(card.title)}</span>
          <span class="px-2 py-0.5 rounded border font-bold text-[10px] ${badgeCls}">${escapeHtml(card._resolvedStatus || card.status)}</span>
        </div>
        <div class="text-slate-300">${escapeHtml(card.reason || '')}</div>
        ${card.method ? `<div class="font-mono text-sky-300">${escapeHtml(card.method)} ${escapeHtml(card.url || '')} (${escapeHtml(card.environment || '')})</div>` : ''}
        ${card.monitor_name ? `<div class="text-slate-300">Monitor: <strong>${escapeHtml(card.monitor_name)}</strong> &bull; Every ${Math.round((card.interval_sec || 300) / 60)}m</div>` : ''}
        ${Array.isArray(card.assertions) ? `<div class="space-y-1">${card.assertions.map((a) => `<div class="font-mono text-[10px] px-2 py-1 rounded bg-slate-900/70 text-sky-300">${escapeHtml(a.type)} ${escapeHtml(a.target || '')} ${escapeHtml(a.operator)} ${escapeHtml(a.expected || '')}</div>`).join('')}</div>` : ''}
        ${!resolved ? `
          <div class="flex gap-2 pt-1">
            <button type="button" onclick="window._aiConfirmAction(${card.action_id}, true)" class="px-3 py-1.5 rounded bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold cursor-pointer">Confirm</button>
            <button type="button" onclick="window._aiConfirmAction(${card.action_id}, false)" class="px-3 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-300 cursor-pointer">Cancel</button>
          </div>
        ` : ''}
      </div>
    `;
  }

  if (card.kind === 'collection_report') {
    return `
      <div class="p-3 rounded-lg ha-elevated border border-slate-700/80 space-y-2 text-[11px]">
        <div class="flex items-center justify-between">
          <span class="font-bold text-slate-200">${escapeHtml(card.title)}</span>
          <span class="px-2 py-0.5 rounded border font-bold text-[10px] ${badgeCls}">${escapeHtml(card.status)}</span>
        </div>
        <div class="grid grid-cols-3 gap-2 text-center">
          <div class="p-1.5 rounded bg-slate-900/70"><div class="text-slate-400 text-[10px]">Tested</div><div class="font-bold">${card.total_tested}</div></div>
          <div class="p-1.5 rounded bg-slate-900/70"><div class="text-emerald-400 text-[10px]">Passed</div><div class="font-bold text-emerald-300">${card.successful}</div></div>
          <div class="p-1.5 rounded bg-slate-900/70"><div class="text-rose-400 text-[10px]">Failed</div><div class="font-bold text-rose-300">${card.failed}</div></div>
        </div>
        <div class="text-slate-400">Avg: ${card.avg_ms} ms &bull; Auth Failures: ${card.auth_failures} &bull; Assertion Failures: ${card.assertion_failures}</div>
        <div class="space-y-1 max-h-36 overflow-y-auto">
          ${(card.endpoints || []).map((ep) => `
            <div class="flex items-center justify-between px-2 py-1 rounded bg-slate-900/60">
              <span class="truncate"><span class="font-mono text-sky-400">${escapeHtml(ep.method)}</span> ${escapeHtml(ep.name)}</span>
              <span class="font-mono ${ep.passed ? 'text-emerald-400' : 'text-rose-400'}">${ep.status_code || 'ERR'} (${ep.total_ms}ms)</span>
            </div>
          `).join('')}
        </div>
      </div>
    `;
  }

  return `
    <div class="p-2.5 rounded-lg ha-elevated border border-slate-700/80 space-y-1 text-[11px]">
      <div class="flex items-center justify-between">
        <span class="font-bold text-slate-200">${escapeHtml(card.title || 'Result')}</span>
        <span class="px-2 py-0.5 rounded border font-bold text-[10px] ${badgeCls}">${escapeHtml(card.status || 'INFO')}</span>
      </div>
      ${card.summary ? `<div class="text-slate-300">${escapeHtml(card.summary)}</div>` : ''}
    </div>
  `;
}

function renderAiMessages() {
  const box = $('ai-messages');
  if (!state.ai.messages.length) {
    box.innerHTML = `
      <div class="p-3.5 rounded-xl ha-elevated border border-sky-500/20 space-y-2 text-xs text-slate-300">
        <div class="font-semibold text-sky-400">Hi! I'm your HealthAlpha AI Assistant.</div>
        <p class="text-slate-400 leading-relaxed">
          I inspect your active Workbench request, environment, collections, monitors, and incidents to run real tests, verify API keys, generate assertions, and create monitors.
        </p>
        <div class="text-[11px] text-slate-400">Pick a suggested prompt below or ask anything in plain English.</div>
      </div>
    `;
    return;
  }

  box.innerHTML = state.ai.messages.map((m) => {
    const isUser = m.role === 'user';
    const cards = (m.metadata && Array.isArray(m.metadata.tool_cards)) ? m.metadata.tool_cards : [];
    if (isUser) {
      return `
        <div class="flex justify-end">
          <div class="max-w-[88%] px-3 py-2 rounded-xl bg-sky-500/20 border border-sky-500/35 text-slate-100 leading-relaxed">
            ${formatAiText(m.message)}
          </div>
        </div>
      `;
    }
    return `
      <div class="space-y-2">
        <div class="max-w-[95%] px-3 py-2.5 rounded-xl ha-elevated text-slate-200 leading-relaxed">
          ${formatAiText(m.message)}
        </div>
        ${cards.map(renderToolCard).join('')}
      </div>
    `;
  }).join('');

  box.scrollTop = box.scrollHeight;
}

function applyAiWorkbenchSync(sync) {
  if (!sync) return;
  if (sync.live_response && sync.live_response.response) {
    renderLiveResponse(sync.live_response.response, sync.live_response.assertion_eval);
  }
  if (Array.isArray(sync.assertions)) {
    $('wb-assertions-rows').innerHTML = '';
    sync.assertions.forEach((a) => addAssertionRow('wb-assertions-rows', a));
    if (sync.endpoint_id) {
      const ep = state.endpoints.find((e) => Number(e.id) === Number(sync.endpoint_id));
      if (ep) ep.assertions = sync.assertions;
    }
    toast('Workbench assertions updated', 'success');
  }
  if (sync.refresh_monitors && state.currentView === 'monitors') {
    loadMonitors();
  }
}

async function sendAiMessage(rawText) {
  const msg = String(rawText || '').trim();
  if (!msg || state.ai.busy || !state.currentWorkspaceId) return;

  if (!state.ai.open) toggleAiAssistantPanel(true);
  $('ai-input').value = '';
  state.ai.messages.push({ role: 'user', message: msg, metadata: {} });
  renderAiMessages();

  state.ai.busy = true;
  $('ai-typing').classList.remove('hidden');
  $('btn-ai-send').disabled = true;

  try {
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/ai/chat`, {
      method: 'POST',
      body: JSON.stringify({
        conversation_id: state.ai.conversationId,
        message: msg,
        workbench_draft: buildWorkbenchPayload(),
        last_response: state.ai.lastResponse,
      }),
    });
    if (res.conversation_id) state.ai.conversationId = res.conversation_id;
    state.ai.messages.push({
      role: 'assistant',
      message: res.reply || 'Done.',
      metadata: { tool_cards: res.tool_cards || [], pending_confirmations: res.pending_confirmations || [] },
    });
    applyAiWorkbenchSync(res.workbench_sync);
    renderAiMessages();
  } catch (err) {
    state.ai.messages.push({
      role: 'assistant',
      message: `Error: ${err.message}`,
      metadata: {},
    });
    renderAiMessages();
    toast(err.message, 'error');
  } finally {
    state.ai.busy = false;
    $('ai-typing').classList.add('hidden');
    $('btn-ai-send').disabled = false;
  }
}

window._aiConfirmAction = async function (actionId, approve) {
  if (!state.currentWorkspaceId || state.ai.busy) return;
  state.ai.busy = true;
  $('ai-typing').classList.remove('hidden');
  try {
    const res = await api(`/api/workspaces/${state.currentWorkspaceId}/ai/confirm`, {
      method: 'POST',
      body: JSON.stringify({
        action_id: actionId,
        approve: !!approve,
        conversation_id: state.ai.conversationId,
        workbench_draft: buildWorkbenchPayload(),
      }),
    });
    // Mark card resolved in local history
    state.ai.messages.forEach((m) => {
      const cards = m.metadata?.tool_cards || [];
      cards.forEach((c) => {
        if (Number(c.action_id) === Number(actionId)) {
          c._resolvedStatus = approve ? 'CONFIRMED' : 'CANCELLED';
        }
      });
    });
    state.ai.messages.push({
      role: 'assistant',
      message: res.message || res.error || 'Action processed.',
      metadata: { tool_cards: res.tool_cards || [] },
    });
    applyAiWorkbenchSync(res.workbench_sync);
    renderAiMessages();
    if (res.ok) toast(approve ? 'Action executed' : 'Action cancelled', 'info');
    else if (res.error) toast(res.error, 'error');
  } catch (err) {
    toast(err.message, 'error');
  } finally {
    state.ai.busy = false;
    $('ai-typing').classList.add('hidden');
  }
};

async function clearAiConversation() {
  if (!state.currentWorkspaceId) return;
  if (state.ai.conversationId) {
    try {
      await api(`/api/workspaces/${state.currentWorkspaceId}/ai/conversations/${state.ai.conversationId}`, {
        method: 'DELETE',
      });
    } catch {}
  }
  state.ai.conversationId = null;
  state.ai.messages = [];
  renderAiMessages();
  toast('AI conversation cleared', 'info');
}

function maybeAutoStartTour() {
  if (!state.user) return;
  if (!localStorage.getItem(tourStorageKey())) {
    setTimeout(() => {
      if (state.user && !$('app-shell').classList.contains('hidden')) {
        startTour(0);
      }
    }, 600);
  }
}

document.addEventListener('DOMContentLoaded', bootstrap);
