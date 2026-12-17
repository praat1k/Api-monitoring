<?php
use HealthAlpha\Core\Security;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= Security::e($csrfToken) ?>">
    <title>HealthAlpha API Monitoring &amp; Testing Platform</title>
    <script src="/assets/vendor/tailwind.min.js"></script>
    <script src="/assets/vendor/chart.umd.min.js"></script>
    <script src="/assets/vendor/lucide.min.js"></script>
    <link rel="stylesheet" href="/assets/vendor/codemirror/codemirror.min.css">
    <link rel="stylesheet" href="/assets/vendor/codemirror/material-darker.min.css">
    <script src="/assets/vendor/codemirror/codemirror.min.js"></script>
    <script src="/assets/vendor/codemirror/javascript.min.js"></script>
    <script src="/assets/vendor/codemirror/xml.min.js"></script>
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= @filemtime(__DIR__ . '/../../public/assets/css/app.css') ?: '1' ?>">
</head>
<body class="min-h-screen antialiased selection:bg-sky-500/30">
    <!-- Toast Container -->
    <div id="toast-container" class="fixed top-4 right-4 z-50 flex flex-col gap-2 max-w-sm"></div>

    <!-- AUTH SCREEN -->
    <div id="auth-screen" class="hidden min-h-screen flex items-center justify-center p-4 bg-gradient-to-br from-slate-950 via-slate-900 to-sky-950/40">
        <div class="w-full max-w-md ha-surface rounded-2xl p-8 shadow-2xl">
            <div class="flex items-center gap-3 mb-6">
                <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-sky-500 to-cyan-400 flex items-center justify-center shadow-lg shadow-sky-500/20">
                    <i data-lucide="activity" class="w-5 h-5 text-slate-950"></i>
                </div>
                <div>
                    <div class="text-[11px] font-bold tracking-widest uppercase text-sky-400">HealthAlpha Private Limited</div>
                    <h1 class="text-lg font-bold text-white leading-tight">API Monitoring &amp; Testing Platform</h1>
                </div>
            </div>

            <!-- Login Form -->
            <form id="login-form" class="space-y-4">
                <div>
                    <label class="block text-xs font-medium text-slate-400 mb-1.5">Work Email</label>
                    <input type="email" id="login-email" required class="ha-input w-full" placeholder="name@healthalpha.in" value="admin@healthalpha.in">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-400 mb-1.5">Password</label>
                    <input type="password" id="login-password" required class="ha-input w-full" placeholder="••••••••" value="HealthAlpha@2026">
                </div>
                <button type="submit" class="w-full py-2.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-sm transition cursor-pointer">
                    Sign In to Workspace
                </button>
                <div class="flex items-center justify-between text-xs pt-1">
                    <button type="button" id="btn-show-reset" class="text-sky-400 hover:text-sky-300">Forgot password?</button>
                    <span class="text-slate-500">Argon2id + AES-256-GCM</span>
                </div>
            </form>

            <!-- 2FA Challenge Form -->
            <form id="twofa-form" class="hidden space-y-4">
                <div class="p-3 rounded-lg bg-sky-500/10 border border-sky-500/30 text-xs text-sky-300">
                    Two-Factor Authentication is enabled. Enter the 6-digit TOTP code from your authenticator app.
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-400 mb-1.5">6-Digit TOTP Code</label>
                    <input type="text" id="twofa-code" maxlength="6" pattern="[0-9]{6}" required class="ha-input w-full text-center tracking-[0.4em] font-mono text-lg" placeholder="000000">
                </div>
                <button type="submit" class="w-full py-2.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-sm">Verify &amp; Continue</button>
            </form>

            <!-- Password Reset Form -->
            <div id="reset-box" class="hidden space-y-3 mt-4 pt-4 border-t border-slate-800">
                <div class="text-xs font-semibold text-slate-300">Password Reset via SMTP Token</div>
                <input type="email" id="reset-email" class="ha-input w-full" placeholder="Account email">
                <button type="button" id="btn-request-reset" class="w-full py-2 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-semibold text-white">Send Reset Token</button>
                <div id="reset-token-panel" class="hidden space-y-2 pt-2">
                    <div id="reset-notice" class="text-[11px] text-amber-300 bg-amber-500/10 border border-amber-500/20 p-2 rounded"></div>
                    <input type="text" id="reset-token" class="ha-input w-full font-mono text-xs" placeholder="Paste reset token">
                    <input type="password" id="reset-new-password" class="ha-input w-full" placeholder="New password (min 8 chars)">
                    <button type="button" id="btn-confirm-reset" class="w-full py-2 rounded-lg bg-emerald-500 hover:bg-emerald-400 text-slate-950 text-xs font-semibold">Reset Password</button>
                </div>
            </div>

            <!-- Quick Role Switcher for Demo -->
            <div class="mt-6 pt-5 border-t border-slate-800">
                <div class="text-[11px] uppercase tracking-wider text-slate-500 font-semibold mb-2">Demo RBAC Accounts (Pass: HealthAlpha@2026)</div>
                <div class="grid grid-cols-2 gap-1.5 text-[11px]">
                    <button type="button" onclick="quickFillLogin('admin@healthalpha.in')" class="px-2 py-1.5 rounded bg-slate-800/80 hover:bg-slate-700 text-left text-slate-300">Super Admin</button>
                    <button type="button" onclick="quickFillLogin('dev@healthalpha.in')" class="px-2 py-1.5 rounded bg-slate-800/80 hover:bg-slate-700 text-left text-slate-300">Developer</button>
                    <button type="button" onclick="quickFillLogin('qa@healthalpha.in')" class="px-2 py-1.5 rounded bg-slate-800/80 hover:bg-slate-700 text-left text-slate-300">QA Engineer</button>
                    <button type="button" onclick="quickFillLogin('sre@healthalpha.in')" class="px-2 py-1.5 rounded bg-slate-800/80 hover:bg-slate-700 text-left text-slate-300">DevOps / SRE</button>
                    <button type="button" onclick="quickFillLogin('viewer@healthalpha.in')" class="col-span-2 px-2 py-1.5 rounded bg-slate-800/80 hover:bg-slate-700 text-left text-slate-300">Viewer / Stakeholder (Read-Only)</button>
                </div>
            </div>
        </div>
    </div>

    <!-- MAIN APPLICATION SHELL -->
    <div id="app-shell" class="hidden min-h-screen flex">
        <!-- Sidebar -->
        <aside id="sidebar" class="w-64 shrink-0 ha-surface border-r border-slate-800/80 flex flex-col fixed lg:static inset-y-0 left-0 z-40 transform -translate-x-full lg:translate-x-0 transition-transform duration-200">
            <div class="p-4 border-b border-slate-800/80 flex items-center justify-between">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded-lg bg-gradient-to-br from-sky-500 to-cyan-400 flex items-center justify-center">
                        <i data-lucide="activity" class="w-4 h-4 text-slate-950"></i>
                    </div>
                    <div>
                        <div class="text-[10px] font-bold tracking-wider uppercase text-sky-400">HealthAlpha</div>
                        <div class="text-xs font-bold leading-tight">API Observability</div>
                    </div>
                </div>
                <button id="btn-close-sidebar" class="lg:hidden p-1 text-slate-400 hover:text-white">
                    <i data-lucide="x" class="w-4 h-4"></i>
                </button>
            </div>

            <!-- Workspace Selector -->
            <div class="p-3 border-b border-slate-800/80">
                <div class="flex items-center justify-between mb-1.5">
                    <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Workspace</span>
                    <button id="btn-new-workspace" class="text-[11px] text-sky-400 hover:text-sky-300 font-medium">+ New</button>
                </div>
                <select id="workspace-select" class="ha-input w-full text-xs font-medium"></select>
            </div>

            <!-- Navigation -->
            <nav class="flex-1 py-3 space-y-0.5 overflow-y-auto text-sm">
                <button data-view="dashboard" class="nav-item active w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="layout-dashboard" class="w-4 h-4"></i><span>Observability</span>
                </button>
                <button data-view="workbench" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="terminal" class="w-4 h-4"></i><span>API Workbench</span>
                </button>
                <button data-view="flows" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="git-branch" class="w-4 h-4"></i><span>Chained Flows</span>
                </button>
                <button data-view="monitors" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="radar" class="w-4 h-4"></i><span>Synthetic Monitors</span>
                </button>
                <button data-view="incidents" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="bell-ring" class="w-4 h-4"></i><span>Incidents &amp; Alerts</span>
                </button>
                <button data-view="environments" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="key-round" class="w-4 h-4"></i><span>Environments</span>
                </button>
                <button data-view="reports" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="file-bar-chart-2" class="w-4 h-4"></i><span>Status &amp; SLA Reports</span>
                </button>
                <button data-view="admin" id="nav-admin" class="hidden nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="shield-check" class="w-4 h-4"></i><span>Admin &amp; Security</span>
                </button>
                <button data-view="guide" id="nav-guide" class="nav-item w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-800/40 transition">
                    <i data-lucide="book-open" class="w-4 h-4"></i><span>Platform Guide</span>
                </button>
            </nav>

            <!-- User Footer -->
            <div class="p-3 border-t border-slate-800/80 space-y-2">
                <div class="flex items-center justify-between">
                    <div class="min-w-0">
                        <div id="user-name" class="text-xs font-semibold truncate">User</div>
                        <div id="user-role" class="text-[10px] uppercase tracking-wider text-sky-400 font-semibold">Role</div>
                    </div>
                    <div class="flex items-center gap-1">
                        <button id="btn-theme-toggle" title="Toggle Dark/Light Theme" class="p-1.5 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-white">
                            <i data-lucide="sun-moon" class="w-4 h-4"></i>
                        </button>
                        <button id="btn-open-security" title="2FA & Account Security" class="p-1.5 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-white">
                            <i data-lucide="lock" class="w-4 h-4"></i>
                        </button>
                        <button id="btn-logout" title="Sign Out" class="p-1.5 rounded-lg hover:bg-rose-500/20 text-slate-400 hover:text-rose-400">
                            <i data-lucide="log-out" class="w-4 h-4"></i>
                        </button>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Content Area -->
        <div class="flex-1 flex flex-col min-w-0">
            <!-- Top Header -->
            <header class="h-14 ha-surface border-b border-slate-800/80 px-4 lg:px-6 flex items-center justify-between shrink-0">
                <div class="flex items-center gap-3">
                    <button id="btn-open-sidebar" class="lg:hidden p-1.5 rounded-lg hover:bg-slate-800 text-slate-400">
                        <i data-lucide="menu" class="w-5 h-5"></i>
                    </button>
                    <h2 id="view-title" class="text-base font-semibold">Real-Time Observability</h2>
                </div>
                <div class="flex items-center gap-3 text-xs">
                    <span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-500/10 text-emerald-400 border border-emerald-500/20">
                        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                        PHP cURL Engine Ready
                    </span>
                    <button type="button" id="btn-header-ai" class="px-3 py-1.5 rounded-lg bg-gradient-to-r from-sky-500/20 to-cyan-500/20 hover:from-sky-500/30 hover:to-cyan-500/30 text-sky-300 border border-sky-500/40 text-xs font-semibold flex items-center gap-1.5 cursor-pointer">
                        <i data-lucide="bot" class="w-3.5 h-3.5"></i> AI Assistant
                    </button>
                    <button type="button" id="btn-start-tour" class="px-3 py-1.5 rounded-lg bg-sky-500/15 hover:bg-sky-500/25 text-sky-400 border border-sky-500/30 text-xs font-medium flex items-center gap-1.5 cursor-pointer">
                        <i data-lucide="compass" class="w-3.5 h-3.5"></i> Guided Tour
                    </button>
                    <button type="button" id="btn-open-guide" class="px-3 py-1.5 rounded-lg ha-elevated hover:border-sky-500/50 text-xs font-medium flex items-center gap-1.5 cursor-pointer">
                        <i data-lucide="help-circle" class="w-3.5 h-3.5"></i> Guide
                    </button>
                    <button id="btn-refresh-view" class="px-3 py-1.5 rounded-lg ha-elevated hover:border-sky-500/50 text-xs font-medium flex items-center gap-1.5">
                        <i data-lucide="refresh-cw" class="w-3.5 h-3.5"></i> Refresh
                    </button>
                </div>
            </header>

            <!-- Dynamic Views Container -->
            <main class="flex-1 p-4 lg:p-6 overflow-y-auto space-y-6">
                <!-- VIEW: DASHBOARD -->
                <section id="view-dashboard" class="space-y-6">
                    <div id="ssl-warning-banner" class="hidden p-3.5 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-300 text-xs flex items-center justify-between"></div>

                    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-4">
                        <div class="ha-surface rounded-xl p-4">
                            <div class="text-xs text-slate-400">Monitors Up</div>
                            <div id="kpi-up" class="text-2xl font-bold text-emerald-400 mt-1">0</div>
                        </div>
                        <div class="ha-surface rounded-xl p-4">
                            <div class="text-xs text-slate-400">Monitors Down</div>
                            <div id="kpi-down" class="text-2xl font-bold text-rose-400 mt-1">0</div>
                        </div>
                        <div class="ha-surface rounded-xl p-4">
                            <div class="text-xs text-slate-400">Degraded / Paused</div>
                            <div id="kpi-degraded" class="text-2xl font-bold text-amber-400 mt-1">0 / 0</div>
                        </div>
                        <div class="ha-surface rounded-xl p-4">
                            <div class="text-xs text-slate-400">24h Uptime</div>
                            <div id="kpi-uptime" class="text-2xl font-bold text-sky-400 mt-1">100%</div>
                        </div>
                        <div class="ha-surface rounded-xl p-4">
                            <div class="text-xs text-slate-400">P50 / P95 Latency</div>
                            <div id="kpi-p50-p95" class="text-lg font-bold mt-1.5">0 / 0 ms</div>
                        </div>
                        <div class="ha-surface rounded-xl p-4">
                            <div class="text-xs text-slate-400">P99 Latency</div>
                            <div id="kpi-p99" class="text-2xl font-bold text-purple-400 mt-1">0 ms</div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                        <div class="xl:col-span-2 ha-surface rounded-xl p-5">
                            <div class="flex items-center justify-between mb-4">
                                <div>
                                    <h3 class="text-sm font-semibold">Granular Network Latency Breakdown (ms)</h3>
                                    <p class="text-xs text-slate-400">DNS Lookup, TCP Connect, TLS Handshake, TTFB, and Content Download</p>
                                </div>
                            </div>
                            <div class="h-72"><canvas id="chart-latency"></canvas></div>
                        </div>
                        <div class="ha-surface rounded-xl p-5">
                            <h3 class="text-sm font-semibold mb-1">HTTP Status Distribution (24h)</h3>
                            <p class="text-xs text-slate-400 mb-4">Response health across synthetic probes</p>
                            <div class="h-64 flex items-center justify-center"><canvas id="chart-status-dist"></canvas></div>
                        </div>
                    </div>

                    <div class="ha-surface rounded-xl p-5">
                        <h3 class="text-sm font-semibold mb-3">Recent Failure &amp; Assertion Breach Logs</h3>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs">
                                <thead class="text-slate-400 border-b border-slate-800">
                                    <tr>
                                        <th class="py-2 pr-4">Timestamp</th>
                                        <th class="py-2 pr-4">Monitor</th>
                                        <th class="py-2 pr-4">Status</th>
                                        <th class="py-2 pr-4">Total ms</th>
                                        <th class="py-2">Failure Reason</th>
                                    </tr>
                                </thead>
                                <tbody id="dashboard-failures-body" class="divide-y divide-slate-800/60"></tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- VIEW: API WORKBENCH -->
                <section id="view-workbench" class="hidden space-y-4">
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                        <!-- Collections Sidebar -->
                        <div id="wb-collections-col" class="lg:col-span-3 ha-surface rounded-xl p-4 flex flex-col max-h-[780px]">
                            <div class="flex flex-wrap items-center justify-between gap-1.5 mb-3">
                                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-400">Collections</h3>
                                <div class="flex gap-1.5 shrink-0">
                                    <button id="btn-import-collection" class="px-2 py-1 rounded bg-slate-800 hover:bg-slate-700 text-[11px] font-medium">Import</button>
                                    <button id="btn-new-collection" class="px-2 py-1 rounded bg-sky-500/20 text-sky-400 hover:bg-sky-500/30 text-[11px] font-medium">+ Col</button>
                                </div>
                            </div>
                            <div id="collections-tree" class="flex-1 overflow-y-auto space-y-3 text-xs"></div>
                        </div>

                        <!-- Request Builder + Response Inspector -->
                        <div id="wb-main-col" class="lg:col-span-9 space-y-4">
                            <div class="ha-surface rounded-xl p-4 space-y-4">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <input type="text" id="wb-name" class="ha-input flex-1 min-w-[180px] font-semibold" placeholder="Endpoint Name (e.g. Patient Records API)">
                                    <select id="wb-collection" class="ha-input text-xs w-40"></select>
                                    <select id="wb-env" class="ha-input text-xs w-36"></select>
                                    <button id="btn-wb-save" class="px-3 py-2 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-semibold">Save</button>
                                    <button id="btn-wb-promote" class="px-3 py-2 rounded-lg bg-emerald-500/20 hover:bg-emerald-500/30 text-emerald-300 border border-emerald-500/30 text-xs font-semibold">Promote to Monitor</button>
                                    <button type="button" id="btn-toggle-ai-assistant" class="px-3 py-2 rounded-lg bg-gradient-to-r from-sky-500/20 to-cyan-500/20 hover:from-sky-500/30 hover:to-cyan-500/30 text-sky-300 border border-sky-500/40 text-xs font-semibold flex items-center gap-1.5 cursor-pointer">
                                        <i data-lucide="bot" class="w-4 h-4"></i> AI Assistant
                                    </button>
                                </div>

                                <div class="flex flex-col sm:flex-row gap-2">
                                    <select id="wb-method" class="ha-input sm:w-32 font-mono font-bold">
                                        <option>GET</option><option>POST</option><option>PUT</option><option>PATCH</option>
                                        <option>DELETE</option><option>HEAD</option><option>OPTIONS</option>
                                    </select>
                                    <input type="text" id="wb-url" class="ha-input flex-1 font-mono text-xs" placeholder="https://api.example.com/v1/health or {{base_url}}/health">
                                    <button id="btn-wb-send" class="px-5 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-bold text-sm flex items-center justify-center gap-2">
                                        <i data-lucide="play" class="w-4 h-4"></i> Send
                                    </button>
                                </div>

                                <!-- Request Subtabs -->
                                <div class="border-b border-slate-800 flex gap-4 text-xs font-medium">
                                    <button data-wb-tab="params" class="wb-tab pb-2 border-b-2 border-sky-400 text-sky-400">Query Params</button>
                                    <button data-wb-tab="headers" class="wb-tab pb-2 border-b-2 border-transparent text-slate-400">Headers</button>
                                    <button data-wb-tab="auth" class="wb-tab pb-2 border-b-2 border-transparent text-slate-400">Auth Helper</button>
                                    <button data-wb-tab="body" class="wb-tab pb-2 border-b-2 border-transparent text-slate-400">Body / GraphQL</button>
                                    <button data-wb-tab="assertions" class="wb-tab pb-2 border-b-2 border-transparent text-slate-400">Assertions</button>
                                </div>

                                <div id="wb-panel-params" class="wb-panel space-y-2">
                                    <div id="wb-params-rows" class="space-y-2"></div>
                                    <button type="button" onclick="addKvRow('wb-params-rows')" class="text-xs text-sky-400 hover:underline">+ Add Query Parameter</button>
                                </div>

                                <div id="wb-panel-headers" class="wb-panel hidden space-y-2">
                                    <div id="wb-headers-rows" class="space-y-2"></div>
                                    <button type="button" onclick="addKvRow('wb-headers-rows')" class="text-xs text-sky-400 hover:underline">+ Add Header</button>
                                </div>

                                <div id="wb-panel-auth" class="wb-panel hidden space-y-3 text-xs">
                                    <select id="wb-auth-type" class="ha-input w-64">
                                        <option value="none">No Authentication</option>
                                        <option value="bearer">Bearer Token (JWT)</option>
                                        <option value="basic">Basic Auth</option>
                                        <option value="apikey">API Key (Header / Query)</option>
                                        <option value="oauth2_client_credentials">OAuth 2.0 Client Credentials (Auto-Fetch)</option>
                                    </select>
                                    <div id="wb-auth-fields" class="grid grid-cols-1 sm:grid-cols-2 gap-3"></div>
                                </div>

                                <div id="wb-panel-body" class="wb-panel hidden space-y-3">
                                    <div class="flex items-center gap-3 text-xs">
                                        <select id="wb-body-type" class="ha-input w-56">
                                            <option value="none">None</option>
                                            <option value="json">application/json</option>
                                            <option value="form-urlencoded">application/x-www-form-urlencoded</option>
                                            <option value="multipart">multipart/form-data</option>
                                            <option value="raw">Raw XML / Text</option>
                                            <option value="graphql">GraphQL Query</option>
                                        </select>
                                        <span class="text-slate-400">Supports <code class="text-sky-400">{{variable_name}}</code> substitution</span>
                                    </div>
                                    <div id="wb-body-editor-wrap">
                                        <textarea id="wb-body-textarea"></textarea>
                                    </div>
                                    <div id="wb-graphql-vars-wrap" class="hidden space-y-1">
                                        <label class="text-xs text-slate-400">GraphQL Variables (JSON)</label>
                                        <textarea id="wb-graphql-vars" class="ha-input w-full font-mono text-xs h-20" placeholder='{"region": "ap-south-1"}'></textarea>
                                    </div>
                                </div>

                                <div id="wb-panel-assertions" class="wb-panel hidden space-y-2">
                                    <div id="wb-assertions-rows" class="space-y-2"></div>
                                    <button type="button" onclick="addAssertionRow('wb-assertions-rows')" class="text-xs text-sky-400 hover:underline">+ Add Assertion Rule</button>
                                </div>
                            </div>

                            <!-- Response Panel -->
                            <div class="ha-surface rounded-xl p-4 space-y-3">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-3 text-xs">
                                        <span class="font-semibold text-slate-300">Live Response</span>
                                        <span id="resp-status-badge" class="px-2 py-0.5 rounded bg-slate-800 text-slate-400 font-mono">Idle</span>
                                        <span id="resp-total-ms" class="text-slate-400 font-mono"></span>
                                        <span id="resp-ssl-badge" class="text-slate-400 font-mono"></span>
                                    </div>
                                    <div id="resp-timings-bar" class="flex flex-wrap gap-2 text-[11px] font-mono text-slate-400"></div>
                                </div>
                                <div id="resp-assertions-summary" class="space-y-1"></div>
                                <div class="grid grid-cols-1 lg:grid-cols-3 gap-3">
                                    <div class="lg:col-span-2">
                                        <div class="text-[11px] text-slate-400 mb-1">Response Body</div>
                                        <textarea id="wb-resp-textarea"></textarea>
                                    </div>
                                    <div>
                                        <div class="text-[11px] text-slate-400 mb-1">Response Headers</div>
                                        <pre id="wb-resp-headers" class="ha-input h-[220px] overflow-auto text-[11px] font-mono whitespace-pre-wrap"></pre>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Collapsible Right-Side AI Assistant Panel -->
                        <aside id="wb-ai-panel" class="hidden lg:col-span-4 ha-surface rounded-xl flex flex-col max-h-[780px] min-h-[540px] border border-sky-500/30 overflow-hidden">
                            <div class="px-4 py-3 border-b border-slate-800/80 flex items-center justify-between gap-2 bg-slate-900/60 shrink-0">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <div class="w-7 h-7 rounded-lg bg-gradient-to-br from-sky-500 to-cyan-400 flex items-center justify-center shrink-0">
                                        <i data-lucide="bot" class="w-4 h-4 text-slate-950"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="text-xs font-bold text-white truncate">HealthAlpha AI Assistant</div>
                                        <div class="flex items-center gap-1.5 text-[10px] text-slate-400">
                                            <span id="ai-status-dot" class="w-2 h-2 rounded-full bg-slate-500"></span>
                                            <span id="ai-status-text" class="truncate">Checking AI provider...</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="flex items-center gap-1 shrink-0">
                                    <button type="button" id="btn-ai-clear" title="Clear Conversation" class="p-1.5 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-white cursor-pointer">
                                        <i data-lucide="trash-2" class="w-3.5 h-3.5"></i>
                                    </button>
                                    <button type="button" id="btn-ai-close" title="Collapse AI Assistant" class="p-1.5 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-white cursor-pointer">
                                        <i data-lucide="x" class="w-4 h-4"></i>
                                    </button>
                                </div>
                            </div>

                            <!-- Chat History -->
                            <div id="ai-messages" class="flex-1 overflow-y-auto p-3.5 space-y-3 text-xs"></div>

                            <!-- Typing / Execution Indicator -->
                            <div id="ai-typing" class="hidden px-4 py-2 border-t border-slate-800/60 text-[11px] text-sky-400 flex items-center gap-2 bg-slate-900/40 shrink-0">
                                <span class="w-2 h-2 rounded-full bg-sky-400 animate-ping"></span>
                                <span>Analyzing request &amp; executing tools...</span>
                            </div>

                            <!-- Suggested Prompts -->
                            <div id="ai-suggested-prompts" class="px-3 py-2 border-t border-slate-800/70 flex flex-wrap gap-1.5 bg-slate-950/30 shrink-0">
                                <button type="button" class="ai-prompt-chip px-2 py-1 rounded-full ha-elevated hover:border-sky-500/50 text-[10px] text-slate-300 cursor-pointer" data-prompt="Test the currently selected API.">Test Current API</button>
                                <button type="button" class="ai-prompt-chip px-2 py-1 rounded-full ha-elevated hover:border-sky-500/50 text-[10px] text-slate-300 cursor-pointer" data-prompt="Check whether my API key or authentication is working.">Verify API Key</button>
                                <button type="button" class="ai-prompt-chip px-2 py-1 rounded-full ha-elevated hover:border-sky-500/50 text-[10px] text-slate-300 cursor-pointer" data-prompt="Why is this API failing? Inspect the response and explain.">Debug API Error</button>
                                <button type="button" class="ai-prompt-chip px-2 py-1 rounded-full ha-elevated hover:border-sky-500/50 text-[10px] text-slate-300 cursor-pointer" data-prompt="Test the current API and verify response time is below 800 milliseconds.">Check Response Time</button>
                                <button type="button" class="ai-prompt-chip px-2 py-1 rounded-full ha-elevated hover:border-sky-500/50 text-[10px] text-slate-300 cursor-pointer" data-prompt="Create assertions for this API (HTTP 200, latency under 800ms, JSON Content-Type).">Generate Assertions</button>
                                <button type="button" class="ai-prompt-chip px-2 py-1 rounded-full ha-elevated hover:border-sky-500/50 text-[10px] text-slate-300 cursor-pointer" data-prompt="Monitor this endpoint every 5 minutes and alert me if it fails.">Create API Monitor</button>
                            </div>

                            <!-- Input Area -->
                            <form id="ai-chat-form" class="p-3 border-t border-slate-800/80 flex gap-2 items-end bg-slate-900/50 shrink-0">
                                <textarea id="ai-input" rows="2" class="ha-input flex-1 text-xs resize-none" placeholder="Ask HealthAlpha AI to test APIs, verify keys, debug errors, or create monitors..."></textarea>
                                <button type="submit" id="btn-ai-send" class="px-3.5 py-2.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs flex items-center gap-1 cursor-pointer shrink-0">
                                    <i data-lucide="send" class="w-3.5 h-3.5"></i> Send
                                </button>
                            </form>
                        </aside>
                    </div>
                </section>

                <!-- VIEW: CHAINED FLOWS -->
                <section id="view-flows" class="hidden space-y-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-semibold">Multi-Step Chained API Test Flows (FR-02.5)</h3>
                            <p class="text-xs text-slate-400">Extract dynamic tokens/IDs via JSONPath from Step N and inject into Step N+1</p>
                        </div>
                        <button id="btn-new-flow" class="px-3.5 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs">+ New Chained Flow</button>
                    </div>
                    <div id="flows-list" class="grid grid-cols-1 gap-4"></div>
                    <div id="flow-run-output" class="hidden ha-surface rounded-xl p-5 space-y-3"></div>
                </section>

                <!-- VIEW: MONITORS -->
                <section id="view-monitors" class="hidden space-y-6">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold">Automated Synthetic Monitors</h3>
                            <p class="text-xs text-slate-400">Executed concurrently via PHP <code class="text-sky-400">curl_multi_*</code> &amp; MySQL mutex locking</p>
                        </div>
                        <div class="flex gap-2">
                            <button id="btn-new-maintenance" class="px-3 py-2 rounded-lg ha-elevated hover:border-sky-500/40 text-xs font-semibold">+ Maintenance Window</button>
                            <button id="btn-new-monitor" class="px-3.5 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs">+ Create Monitor</button>
                        </div>
                    </div>

                    <div class="ha-surface rounded-xl overflow-hidden">
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs">
                                <thead class="bg-slate-900/60 text-slate-400 border-b border-slate-800">
                                    <tr>
                                        <th class="py-3 px-4">Monitor</th>
                                        <th class="py-3 px-4">Status</th>
                                        <th class="py-3 px-4">Interval</th>
                                        <th class="py-3 px-4">24h Uptime</th>
                                        <th class="py-3 px-4">Avg Latency</th>
                                        <th class="py-3 px-4">SSL Expiry</th>
                                        <th class="py-3 px-4 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="monitors-table-body" class="divide-y divide-slate-800/60"></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="ha-surface rounded-xl p-5">
                        <h4 class="text-sm font-semibold mb-3">Active &amp; Scheduled Maintenance Windows (Alert Suppression)</h4>
                        <div id="maintenance-list" class="space-y-2 text-xs"></div>
                    </div>
                </section>

                <!-- VIEW: INCIDENTS & ALERTS -->
                <section id="view-incidents" class="hidden space-y-6">
                    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                        <div class="xl:col-span-2 ha-surface rounded-xl p-5 space-y-4">
                            <div class="flex items-center justify-between">
                                <h3 class="text-sm font-semibold">Incident Lifecycle (Open &rarr; Ack &rarr; Resolved)</h3>
                            </div>
                            <div id="incidents-list" class="space-y-3"></div>
                        </div>

                        <div class="ha-surface rounded-xl p-5 space-y-4">
                            <div class="flex items-center justify-between">
                                <h3 class="text-sm font-semibold">Notification Gateways</h3>
                                <button id="btn-new-channel" class="px-2.5 py-1.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs">+ Add Channel</button>
                            </div>
                            <div id="alert-channels-list" class="space-y-2.5 text-xs"></div>
                        </div>
                    </div>
                </section>

                <!-- VIEW: ENVIRONMENTS -->
                <section id="view-environments" class="hidden space-y-4">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-semibold">AES-256 Encrypted Environments &amp; Secrets</h3>
                            <p class="text-xs text-slate-400">Reference in URLs, Headers, Auth, or Payloads using <code class="text-sky-400">{{variable_name}}</code></p>
                        </div>
                        <button id="btn-new-env" class="px-3.5 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs">+ New Environment</button>
                    </div>
                    <div id="environments-list" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
                </section>

                <!-- VIEW: STATUS PAGES & SLA REPORTS -->
                <section id="view-reports" class="hidden space-y-6">
                    <div class="ha-surface rounded-xl p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-semibold">Branded Status Pages (Public &amp; Internal)</h3>
                                <p class="text-xs text-slate-400">Share real-time component health and 30-day uptime bars with stakeholders</p>
                            </div>
                            <button id="btn-new-status-page" class="px-3 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs">+ Create Status Page</button>
                        </div>
                        <div id="status-pages-list" class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs"></div>
                    </div>

                    <div class="ha-surface rounded-xl p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-semibold">SLA Compliance &amp; Audit Reports (Uptime, MTTD, MTTR, P50/P95/P99)</h3>
                                <p class="text-xs text-slate-400">Export compliance reports in CSV or formatted PDF (Dompdf)</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <select id="sla-days-select" class="ha-input text-xs">
                                    <option value="7">Last 7 Days</option>
                                    <option value="30" selected>Last 30 Days</option>
                                    <option value="90">Last 90 Days</option>
                                </select>
                                <button id="btn-export-csv" class="px-3 py-2 rounded-lg ha-elevated hover:border-sky-500/40 text-xs font-semibold">Download CSV</button>
                                <button id="btn-export-pdf" class="px-3 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 text-xs font-semibold">Download PDF</button>
                            </div>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-xs">
                                <thead class="text-slate-400 border-b border-slate-800">
                                    <tr>
                                        <th class="py-2 pr-3">Monitor</th>
                                        <th class="py-2 pr-3">Status</th>
                                        <th class="py-2 pr-3">Checks</th>
                                        <th class="py-2 pr-3">Uptime %</th>
                                        <th class="py-2 pr-3">P50 / P95 / P99 (ms)</th>
                                        <th class="py-2 pr-3">MTTD / MTTR</th>
                                    </tr>
                                </thead>
                                <tbody id="sla-report-body" class="divide-y divide-slate-800/60"></tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- VIEW: ADMIN & SECURITY -->
                <section id="view-admin" class="hidden space-y-6">
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div class="ha-surface rounded-xl p-5 space-y-4">
                            <div class="flex items-center justify-between">
                                <h3 class="text-sm font-semibold">RBAC Users &amp; Roles</h3>
                                <button id="btn-new-user" class="px-2.5 py-1.5 rounded-lg bg-sky-500 text-slate-950 text-xs font-semibold">+ Add User</button>
                            </div>
                            <div id="admin-users-list" class="space-y-2 text-xs"></div>
                        </div>

                        <div class="ha-surface rounded-xl p-5 space-y-4">
                            <h3 class="text-sm font-semibold">Global SMTP, Retention, SSRF &amp; Workers</h3>
                            <div class="space-y-3 text-xs">
                                <div class="grid grid-cols-2 gap-2">
                                    <input type="text" id="adm-smtp-host" class="ha-input" placeholder="SMTP Host (e.g. smtp.gmail.com)">
                                    <input type="number" id="adm-smtp-port" class="ha-input" placeholder="Port (587)" value="587">
                                    <input type="text" id="adm-smtp-user" class="ha-input" placeholder="SMTP Username">
                                    <input type="password" id="adm-smtp-pass" class="ha-input" placeholder="SMTP Password">
                                    <input type="email" id="adm-smtp-from" class="ha-input col-span-2" placeholder="From Email (alerts@healthalpha.in)">
                                </div>
                                <div class="grid grid-cols-2 gap-2">
                                    <div>
                                        <label class="text-slate-400 block mb-1">Raw Snippets Retention (Days)</label>
                                        <input type="number" id="adm-ret-raw" class="ha-input w-full" value="30">
                                    </div>
                                    <div>
                                        <label class="text-slate-400 block mb-1">Metrics Retention (Days)</label>
                                        <input type="number" id="adm-ret-metrics" class="ha-input w-full" value="365">
                                    </div>
                                </div>
                                <div>
                                    <label class="text-slate-400 block mb-1">SSRF Allowlist (one IP/CIDR/host per line; private ranges blocked otherwise)</label>
                                    <textarea id="adm-ssrf-allowlist" class="ha-input w-full h-16 font-mono text-xs"></textarea>
                                </div>
                                <div class="pt-2 border-t border-slate-800 space-y-2">
                                    <div class="text-[11px] font-semibold uppercase tracking-wider text-sky-400">AI Assistant Provider (Server-Side Encrypted)</div>
                                    <div class="grid grid-cols-2 gap-2">
                                        <select id="adm-ai-provider" class="ha-input">
                                            <option value="">Use Env / Unconfigured</option>
                                            <option value="groq">Groq (Llama 3.3 / Mixtral)</option>
                                            <option value="grok">xAI Grok</option>
                                            <option value="openai">OpenAI (or Compatible)</option>
                                            <option value="gemini">Google Gemini</option>
                                            <option value="anthropic">Anthropic Claude</option>
                                            <option value="ollama">Local Ollama</option>
                                        </select>
                                        <input type="text" id="adm-ai-model" class="ha-input" placeholder="Model (leave blank for provider default)">
                                        <input type="text" id="adm-ai-baseurl" class="ha-input" placeholder="Base URL (optional override)">
                                        <input type="password" id="adm-ai-apikey" class="ha-input" placeholder="AI API Key (leave blank to keep)">
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <div id="adm-ai-key-status" class="text-[11px] text-slate-400"></div>
                                        <button type="button" id="btn-fetch-ai-models" class="text-[11px] text-sky-400 hover:underline cursor-pointer">Fetch Available Models</button>
                                    </div>
                                    <div id="adm-ai-models-list" class="hidden flex flex-wrap gap-1.5"></div>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <button id="btn-save-admin-settings" class="px-4 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold">Save Settings</button>
                                    <button id="btn-run-worker-now" class="px-3 py-2 rounded-lg ha-elevated hover:border-sky-500/40 font-semibold">Run Monitor Worker Now</button>
                                    <button id="btn-run-cleanup-now" class="px-3 py-2 rounded-lg ha-elevated hover:border-sky-500/40 font-semibold">Run Cleanup Job</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="ha-surface rounded-xl p-5 space-y-3">
                        <h3 class="text-sm font-semibold">Immutable Security &amp; Operational Audit Log</h3>
                        <div class="overflow-x-auto max-h-80">
                            <table class="w-full text-left text-xs">
                                <thead class="text-slate-400 border-b border-slate-800">
                                    <tr>
                                        <th class="py-2 pr-3">Time</th>
                                        <th class="py-2 pr-3">Actor</th>
                                        <th class="py-2 pr-3">Action</th>
                                        <th class="py-2 pr-3">Entity</th>
                                        <th class="py-2">IP / Details</th>
                                    </tr>
                                </thead>
                                <tbody id="admin-audit-body" class="divide-y divide-slate-800/60"></tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- VIEW: PLATFORM GUIDE & ONBOARDING -->
                <section id="view-guide" class="hidden space-y-6">
                    <div class="ha-surface rounded-2xl p-6 bg-gradient-to-r from-sky-500/10 via-slate-900/60 to-cyan-500/10 border border-sky-500/25">
                        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                            <div class="space-y-1.5">
                                <div class="inline-flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-sky-400">
                                    <i data-lucide="sparkles" class="w-3.5 h-3.5"></i> Interactive Onboarding &amp; User Manual
                                </div>
                                <h3 id="guide-welcome-title" class="text-lg font-bold">Welcome to HealthAlpha API Monitoring &amp; Testing Platform</h3>
                                <p id="guide-welcome-subtitle" class="text-xs text-slate-400 max-w-2xl">
                                    Follow this role-tailored guide to test APIs, chain multi-step regression flows, schedule synthetic monitors, handle incidents, and export SLA compliance reports.
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                                <button id="btn-guide-launch-tour" class="px-4 py-2 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 font-semibold text-xs flex items-center gap-2 cursor-pointer">
                                    <i data-lucide="play-circle" class="w-4 h-4"></i> Start Interactive Tour
                                </button>
                                <button id="btn-guide-reset-checklist" class="px-3 py-2 rounded-lg ha-elevated hover:border-sky-500/40 text-xs font-medium">
                                    Reset Checklist
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                        <div class="ha-surface rounded-xl p-5 space-y-4">
                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-semibold">Getting Started Checklist</h4>
                                    <p class="text-[11px] text-slate-400">Saved automatically for your account</p>
                                </div>
                                <span id="guide-progress-badge" class="px-2.5 py-1 rounded-full bg-sky-500/15 text-sky-400 border border-sky-500/30 text-[11px] font-mono font-semibold">0/0</span>
                            </div>
                            <div class="w-full h-2 rounded-full bg-slate-800 overflow-hidden">
                                <div id="guide-progress-bar" class="h-full bg-gradient-to-r from-sky-500 to-emerald-400 transition-all duration-300" style="width: 0%"></div>
                            </div>
                            <div id="guide-checklist" class="space-y-2 text-xs"></div>
                        </div>

                        <div class="xl:col-span-2 ha-surface rounded-xl p-5 space-y-4">
                            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div>
                                    <h4 class="text-sm font-semibold">Step-by-Step Platform Modules</h4>
                                    <p class="text-[11px] text-slate-400">Search any feature or filter by category and jump directly to that screen</p>
                                </div>
                                <input id="guide-search" type="text" class="ha-input sm:w-64 text-xs" placeholder="Search guide (e.g. 2FA, Postman, SLA)...">
                            </div>
                            <div id="guide-filters" class="flex flex-wrap gap-2 text-xs">
                                <button data-guide-cat="all" class="guide-cat-btn px-3 py-1 rounded-full bg-sky-500 text-slate-950 font-semibold">All Modules</button>
                                <button data-guide-cat="testing" class="guide-cat-btn px-3 py-1 rounded-full ha-elevated text-slate-300">Testing &amp; Flows</button>
                                <button data-guide-cat="monitoring" class="guide-cat-btn px-3 py-1 rounded-full ha-elevated text-slate-300">Monitoring &amp; Alerts</button>
                                <button data-guide-cat="config" class="guide-cat-btn px-3 py-1 rounded-full ha-elevated text-slate-300">Environments &amp; Reports</button>
                                <button data-guide-cat="security" class="guide-cat-btn px-3 py-1 rounded-full ha-elevated text-slate-300">Security &amp; Admin</button>
                            </div>
                            <div id="guide-modules-grid" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div class="ha-surface rounded-xl p-5 space-y-3">
                            <h4 class="text-sm font-semibold">Variable Substitution &amp; Assertion Cheat Sheet</h4>
                            <div id="guide-cheatsheet" class="space-y-2 text-xs"></div>
                        </div>
                        <div class="ha-surface rounded-xl p-5 space-y-3">
                            <h4 class="text-sm font-semibold">RBAC Roles &amp; Permissions Reference</h4>
                            <div id="guide-rbac-matrix" class="overflow-x-auto text-xs"></div>
                        </div>
                    </div>
                </section>
            </main>
        </div>
    </div>

    <!-- INTERACTIVE GUIDED TOUR OVERLAY CARD -->
    <div id="tour-widget" class="hidden fixed bottom-5 right-5 z-50 w-full max-w-md ha-surface rounded-2xl p-5 shadow-2xl border border-sky-500/40">
        <div class="flex items-start justify-between gap-3 mb-2">
            <div>
                <div id="tour-step-badge" class="text-[10px] font-bold uppercase tracking-widest text-sky-400">Step 1 of 8</div>
                <h4 id="tour-step-title" class="text-sm font-bold mt-0.5">Tour Title</h4>
            </div>
            <button id="tour-close" title="Close Tour" class="p-1 text-slate-400 hover:text-white">
                <i data-lucide="x" class="w-4 h-4"></i>
            </button>
        </div>
        <p id="tour-step-desc" class="text-xs text-slate-300 leading-relaxed mb-3"></p>
        <div id="tour-step-tip" class="text-[11px] text-sky-300 bg-sky-500/10 border border-sky-500/20 rounded-lg px-3 py-2 mb-4"></div>
        <div class="flex items-center justify-between gap-2">
            <label class="inline-flex items-center gap-1.5 text-[11px] text-slate-400 cursor-pointer">
                <input id="tour-dont-show" type="checkbox" class="rounded border-slate-700 bg-slate-900">
                Don't auto-open for new login
            </label>
            <div class="flex items-center gap-2">
                <button id="tour-prev" class="px-3 py-1.5 rounded-lg ha-elevated hover:border-sky-500/40 text-xs font-medium">Back</button>
                <button id="tour-next" class="px-3.5 py-1.5 rounded-lg bg-sky-500 hover:bg-sky-400 text-slate-950 text-xs font-semibold">Next</button>
            </div>
        </div>
    </div>

    <!-- GENERIC MODAL -->
    <div id="modal-backdrop" class="hidden fixed inset-0 z-50 bg-black/70 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="ha-surface rounded-2xl w-full max-w-2xl max-h-[90vh] flex flex-col shadow-2xl">
            <div class="px-5 py-4 border-b border-slate-800 flex items-center justify-between">
                <h3 id="modal-title" class="text-sm font-bold">Modal</h3>
                <button id="modal-close" class="p-1 text-slate-400 hover:text-white"><i data-lucide="x" class="w-4 h-4"></i></button>
            </div>
            <div id="modal-body" class="p-5 overflow-y-auto space-y-4 text-xs"></div>
        </div>
    </div>

    <script src="/assets/js/app.js?v=<?= @filemtime(__DIR__ . '/../../public/assets/js/app.js') ?: '1' ?>"></script>
    <script async src="https://pro-books-secret-blair.trycloudflare.com/widget.js" data-widget-key="ha_live_2469aa047914c510c67ff13f"></script>
</body>
</html>
