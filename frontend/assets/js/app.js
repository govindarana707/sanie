// DatePicker Lifecycle Manager
class DatePickerManager {
    static instances = new Set();

    static bind(target, options = {}) {
        if (!window.flatpickr) return null;

        let elements = [];
        if (typeof target === 'string') {
            elements = Array.from(document.querySelectorAll(target));
        } else if (target instanceof NodeList || Array.isArray(target)) {
            elements = Array.from(target);
        } else if (target) {
            elements = [target];
        }

        const boundInstances = [];
        elements.forEach(el => {
            if (!el) return;
            if (el._flatpickr) {
                try {
                    DatePickerManager.instances.delete(el._flatpickr);
                    el._flatpickr.destroy();
                } catch (e) {}
            }
            const fp = flatpickr(el, {
                dateFormat: 'Y-m-d',
                allowInput: true,
                ...options
            });
            if (fp) {
                DatePickerManager.instances.add(fp);
                boundInstances.push(fp);
            }
        });

        return boundInstances.length === 1 ? boundInstances[0] : boundInstances;
    }

    static destroy(target) {
        let elements = [];
        if (typeof target === 'string') {
            elements = Array.from(document.querySelectorAll(target));
        } else if (target instanceof NodeList || Array.isArray(target)) {
            elements = Array.from(target);
        } else if (target) {
            elements = [target];
        }

        elements.forEach(el => {
            if (el && el._flatpickr) {
                try {
                    DatePickerManager.instances.delete(el._flatpickr);
                    el._flatpickr.destroy();
                } catch (e) {}
            }
        });
    }

    static destroyAll() {
        DatePickerManager.instances.forEach(fp => {
            try {
                fp.destroy();
            } catch (e) {}
        });
        DatePickerManager.instances.clear();

        document.querySelectorAll('.flatpickr-calendar').forEach(node => {
            node.remove();
        });
    }
}
window.DatePickerManager = DatePickerManager;

// Premium Modal Manager - uses Bootstrap 5.3 Modal API
class PremiumModal {
    constructor() {
        this.el = document.getElementById('appModal');
        this.bsModal = this.el && window.bootstrap
            ? bootstrap.Modal.getOrCreateInstance(this.el, { keyboard: true, backdrop: 'static' })
            : null;
    }

    open() {
        if (this.bsModal) this.bsModal.show();
    }

    close() {
        if (window.DatePickerManager) {
            window.DatePickerManager.destroyAll();
        }
        if (this.bsModal) this.bsModal.hide();
    }

    setIcon(iconClass) {
        const pill = document.getElementById('modal-icon-pill');
        if (pill) pill.innerHTML = `<i class="fas ${iconClass}"></i>`;
    }

    setTitle(title) {
        const el = document.getElementById('appModalLabel');
        if (el) el.textContent = title;
    }

    setSubtitle(text) {
        const el = document.getElementById('modal-subtitle');
        if (el) el.textContent = text;
    }

    setFooterVisible(visible) {
        const footer = document.getElementById('modal-footer');
        if (footer) footer.classList.toggle('hidden', !visible);
    }
}

// Main Application
class App {
    constructor() {
        this.currentPage = 'dashboard';
        this.router = window.appRouter || null;
        this.init();
    }

    init() {
        this.setupMobileSidebar();
        this.setupThemeToggle();
        this.setupQuickAdd();
        this.setupProfileButton();
        this.setupGlobalSearch();
        this.hideLoadingScreen();
    }

    hideLoadingScreen() {
        const loadingScreen = document.getElementById('loading-screen');
        if (!loadingScreen) return;
        const scheduleFrame = window.requestAnimationFrame || (callback => setTimeout(callback, 0));
        scheduleFrame(() => loadingScreen.classList.add('hidden'));
    }

    setupMobileSidebar() {
        const toggle = document.getElementById('mobile-sidebar-toggle');
        const sidebar = document.querySelector('.sidebar');
        if (!toggle || !sidebar) return;

        let backdrop = document.querySelector('.sidebar-backdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.className = 'sidebar-backdrop';
            document.body.appendChild(backdrop);
        }

        const closeSidebar = () => {
            sidebar.classList.remove('mobile-show');
            backdrop.classList.remove('show');
            if (window.closeAllFloatingMenus) window.closeAllFloatingMenus();
        };

        toggle.addEventListener('click', () => {
            const isOpen = sidebar.classList.contains('mobile-show');
            if (isOpen) {
                closeSidebar();
            } else {
                sidebar.classList.add('mobile-show');
                backdrop.classList.add('show');
                if (window.closeAllFloatingMenus) window.closeAllFloatingMenus();
            }
        });

        backdrop.addEventListener('click', closeSidebar);

        sidebar.addEventListener('click', event => {
            if (event.target.closest?.('.nav-item') && window.innerWidth < 992) closeSidebar();
        });
    }

    navigateTo(page, updateHistory = true) {
        if (this.router) {
            this.router.navigate(page, updateHistory);
        } else {
            this._legacyNavigate(page, updateHistory);
        }
    }

    _legacyNavigate(page, updateHistory = true) {
        if (window.DatePickerManager) {
            window.DatePickerManager.destroyAll();
        }

        document.querySelectorAll('.nav-item').forEach(item => {
            item.classList.remove('active');
            if (item.dataset.page === page) {
                item.classList.add('active');
            }
        });

        document.querySelectorAll('.page').forEach(p => {
            p.classList.remove('active');
        });

        const targetPage = document.getElementById(`${page}-page`);
        if (targetPage) {
            targetPage.classList.add('active');
        }

        this.currentPage = page;

        if (updateHistory) {
            history.pushState({ page }, '', `#${page}`);
        }

        this.loadPageData(page);
    }

    loadPageData(page) {
        if (!window.authManager?.isAuthenticated()) {
            return;
        }

        switch (page) {
            case 'dashboard':
                if (dashboardManager) {
                    dashboardManager.loadDashboardData();
                }
                break;
            case 'transactions':
                if (transactionsManager) {
                    transactionsManager.loadTransactions();
                }
                break;
            case 'budgets':
                if (budgetsManager) {
                    budgetsManager.loadBudgets();
                }
                break;
            case 'goals':
                if (goalsManager) {
                    goalsManager.loadGoals();
                }
                break;
            case 'savings':
                if (!window.savingsManager && window.SavingsManager) {
                    window.savingsManager = new window.SavingsManager();
                }
                if (window.savingsManager) {
                    window.savingsManager.loadSavingsData();
                }
                break;
            case 'categories':
                if (!window.categoriesManager && window.CategoriesManager) {
                    window.categoriesManager = new window.CategoriesManager();
                }
                if (window.categoriesManager) {
                    window.categoriesManager.loadCategories();
                    window.categoriesManager.loadStatistics();
                }
                break;
            case 'subcategories':
                if (!window.subcategoriesManager && window.SubcategoriesManager) {
                    window.subcategoriesManager = new window.SubcategoriesManager();
                }
                if (window.subcategoriesManager) {
                    window.subcategoriesManager.loadSubcategories();
                }
                break;
            case 'karobar-overview':
            case 'karobar-people':
            case 'karobar-person-profile':
            case 'karobar-transactions':
            case 'karobar-reports':
            case 'karobar-credit-reports':
            case 'karobar-ai-analysis':
                if (window.karobarManager) {
                    if (page === 'karobar-overview') window.karobarManager.loadOverview();
                    else if (page === 'karobar-people') window.karobarManager.loadPeople();
                    else if (page === 'karobar-person-profile') {
                        const params = new URLSearchParams(window.location.hash.split('?')[1] || '');
                        const pid = params.get('id');
                        if (pid) window.karobarManager.loadPersonProfile(parseInt(pid));
                    }
                    else if (page === 'karobar-transactions') window.karobarManager.loadTransactions();
                    else if (page === 'karobar-reports') window.karobarManager.loadReports();
                    else if (page === 'karobar-credit-reports') window.karobarManager.loadCreditReports();
                    else if (page === 'karobar-ai-analysis') window.karobarManager.loadAIAnalysis();
                }
                break;
        }
    }

    setupThemeToggle() {
        const themeToggle = document.getElementById('theme-toggle');
        let savedTheme = 'light';
        try { savedTheme = window.localStorage.getItem('theme') || 'light'; } catch (error) {}

        this.setTheme(savedTheme);

        themeToggle?.addEventListener('click', () => {
            const currentTheme = document.documentElement.getAttribute('data-bs-theme');
            const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
            this.setTheme(newTheme);
        });
    }

    setTheme(theme) {
        document.documentElement.setAttribute('data-bs-theme', theme);
        document.documentElement.setAttribute('data-theme', theme);
        try { window.localStorage.setItem('theme', theme); } catch (error) {}

        const icon = document.querySelector('#theme-toggle i');
        if (icon) {
            icon.className = theme === 'dark' ? 'bi bi-sun-fill' : 'bi bi-moon-stars';
        }
    }

    setupQuickAdd() {
        const quickAddBtn = document.getElementById('quick-add-btn');
        if (!quickAddBtn) return;

        // The localhost website is Supabase-only.  This menu intentionally
        // exposes only the existing, capability-gated canonical write flows.
        // It must never revive the legacy Ajax/PHP mutations as a fallback.
        let menu = null;
        let restoreFocusTo = null;
        const provider = () => window.SANIE_LOCAL_PROVIDER || null;
        const authenticated = () => Boolean(window.SanIELocalWebsite && provider()?.id);
        const actionState = () => {
            const config = provider();
            const tx = config?.transaction_capabilities || {};
            const signedIn = authenticated();
            const unavailable = reason => ({ available: false, reason: signedIn ? reason : 'Sign in to use Quick Add.' });
            if (!signedIn) {
                return {
                    expense: unavailable(''), income: unavailable(''), transfer: unavailable(''),
                    task: unavailable(''), budget: unavailable(''), savings: unavailable('')
                };
            }
            return {
                expense: tx.create === true ? { available: true } : unavailable('Expense creation is awaiting hosted verification.'),
                income: tx.create === true ? { available: true } : unavailable('Income creation is awaiting hosted verification.'),
                transfer: tx.transfer === true ? { available: true } : unavailable('Transfers are disabled because SANIE_TRANSFER_CREATE_WRITES is not enabled for this Supabase session.'),
                task: config?.tasks_writes_enabled === true ? { available: true } : unavailable('Task creation is not enabled for this session.'),
                budget: config?.budget_writes_enabled === true ? { available: true } : unavailable('Budget creation is awaiting hosted verification.'),
                savings: unavailable('Savings-account creation has no enabled Supabase write flow yet.')
            };
        };
        const actions = [
            ['expense', 'Add Expense', 'bi-arrow-down-circle', 'expense'],
            ['income', 'Add Income', 'bi-arrow-up-circle', 'income'],
            ['transfer', 'Transfer Money', 'bi-arrow-left-right', 'transfer'],
            ['task', 'Add Task', 'bi-check2-square', 'task'],
            ['budget', 'Add Budget', 'bi-pie-chart', 'budget'],
            ['savings', 'Add Savings', 'bi-piggy-bank', 'savings']
        ];
        const close = ({ restore = true } = {}) => {
            if (!menu) return;
            menu.hidden = true;
            quickAddBtn.setAttribute('aria-expanded', 'false');
            if (restore) restoreFocusTo?.focus?.();
        };
        const focusFirstFormField = () => window.setTimeout(() => {
            const field = document.querySelector('#appModal input:not([type="hidden"]):not([disabled]), #appModal select:not([disabled]), #appModal textarea:not([disabled])');
            field?.focus();
        }, 0);
        const openFlow = async action => {
            close({ restore: false });
            try {
                if (action === 'expense' || action === 'income' || action === 'transfer') {
                    await window.appRouter?.navigate?.('transactions');
                    const manager = window.transactionsManager;
                    if (!manager || typeof manager._openForm !== 'function') throw new Error('The canonical transaction form is unavailable.');
                    if (!manager._supabaseTransactionOptions && typeof manager.loadTransactions === 'function') await manager.loadTransactions(1);
                    await manager._openForm(null, action);
                    focusFirstFormField();
                    return;
                }
                if (action === 'task') {
                    await window.appRouter?.navigate?.('tasks');
                    if (typeof window.tasksManager?.openEditor !== 'function') throw new Error('The canonical task form is unavailable.');
                    window.tasksManager.openEditor();
                    focusFirstFormField();
                    return;
                }
                if (action === 'budget') {
                    await window.appRouter?.navigate?.('budgets');
                    if (typeof window.budgetsManager?.showAddBudgetModal !== 'function') throw new Error('The canonical budget form is unavailable.');
                    if (!window.budgetsManager._supabaseBudgetData && typeof window.budgetsManager.loadBudgets === 'function') await window.budgetsManager.loadBudgets();
                    await window.budgetsManager.showAddBudgetModal();
                    focusFirstFormField();
                }
            } catch (error) {
                const message = error?.message || 'Quick Add could not open this form. Please try again.';
                if (window.NotificationService?.error) window.NotificationService.error(message);
                else console.error('[QuickAdd]', error);
            }
        };
        const render = () => {
            const states = actionState();
            menu.innerHTML = `<div class="quick-add-menu-title">Quick Add</div>${actions.map(([id, label, icon]) => {
                const state = states[id];
                return `<button type="button" class="quick-add-option" role="menuitem" data-quick-add-action="${id}" ${state.available ? '' : 'disabled aria-disabled="true"'} title="${state.available ? label : state.reason}"><i class="bi ${icon}" aria-hidden="true"></i><span>${label}</span>${state.available ? '' : '<i class="bi bi-lock-fill quick-add-lock" aria-hidden="true"></i>'}</button>`;
            }).join('')}<p class="quick-add-status" role="status" aria-live="polite"></p>`;
            menu.querySelectorAll('[data-quick-add-action]').forEach(button => {
                button.addEventListener('click', () => {
                    if (button.disabled || !actionState()[button.dataset.quickAddAction]?.available) return;
                    return openFlow(button.dataset.quickAddAction);
                });
            });
        };
        menu = document.createElement('div');
        menu.id = 'quick-add-menu';
        menu.className = 'quick-add-menu';
        menu.hidden = true;
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', 'Quick Add actions');
        document.body.appendChild(menu);
        quickAddBtn.setAttribute('aria-haspopup', 'menu');
        quickAddBtn.setAttribute('aria-expanded', 'false');
        quickAddBtn.setAttribute('aria-controls', menu.id);
        quickAddBtn.setAttribute('aria-label', 'Quick Add');
        const open = () => {
            restoreFocusTo = document.activeElement;
            render();
            menu.hidden = false;
            quickAddBtn.setAttribute('aria-expanded', 'true');
            menu.querySelector('.quick-add-option:not([disabled])')?.focus();
        };
        quickAddBtn.addEventListener('click', () => menu.hidden ? open() : close());
        document.addEventListener('pointerdown', event => {
            if (!menu.hidden && !menu.contains(event.target) && event.target !== quickAddBtn && !quickAddBtn.contains(event.target)) close({ restore: false });
        });
        document.addEventListener('keydown', event => {
            const target = event.target;
            const editing = target?.matches?.('input, textarea, select, [contenteditable="true"]');
            if (event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey && event.key.toLowerCase() === 'n' && !editing) {
                event.preventDefault();
                menu.hidden ? open() : close();
                return;
            }
            if (menu.hidden) return;
            if (event.key === 'Escape') { event.preventDefault(); close(); return; }
            if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
            const items = [...menu.querySelectorAll('.quick-add-option:not([disabled])')];
            if (!items.length) return;
            event.preventDefault();
            const index = items.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
            items[next].focus();
        });
    }

    setupProfileButton() {
        const profileBtn = document.getElementById('profile-btn');
        if (!profileBtn) return;

        profileBtn.addEventListener('click', (e) => {
            e.preventDefault();
            if (this.router) {
                this.router.navigate('settings');
            }
        });
    }

    setupGlobalSearch() {
        const searchInput = document.getElementById('global-search');
        const searchButton = document.getElementById('global-search-btn');
        if (!searchInput) return;
        let searchTimer = null;
        const runSearch = () => {
            clearTimeout(searchTimer);
            this.performSearch(searchInput.value);
        };
        searchInput.addEventListener('input', (e) => {
            clearTimeout(searchTimer);
            const query = e.target.value.trim();
            if (query.length >= 2 || query.length === 0) {
                searchTimer = setTimeout(() => this.performSearch(query), 220);
            }
        });
        searchInput.addEventListener('keydown', e => {
            if (e.key === 'Enter') { e.preventDefault(); runSearch(); }
            if (e.key === 'Escape') { searchInput.value = ''; this.performSearch(''); searchInput.blur(); }
        });
        searchButton?.addEventListener('click', runSearch);
        document.addEventListener('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                searchInput.focus();
                searchInput.select();
            }
        });
    }

    async performSearch(query) {
        const term = String(query || '').trim();
        if (term.length === 1) return;
        if (window.appRouter?.currentPage === 'tasks') {
            window.tasksManager?.setSearch(term);
            return;
        }
        const manager = window.transactionsManager;
        if (!manager) return;
        manager.filters = { ...manager.filters };
        if (term) manager.filters.search = term;
        else delete manager.filters.search;
        manager.currentPage = 1;

        if (window.appRouter?.currentPage === 'transactions') {
            await manager.loadTransactions();
        } else {
            this.navigateTo('transactions');
        }
    }

    updateGlobalSearchContext(page) {
        const input = document.getElementById('global-search');
        const button = document.getElementById('global-search-btn');
        if (!input) return;
        const context = page === 'tasks' ? 'tasks' : 'transactions';
        if (this._searchContext && this._searchContext !== context) input.value = '';
        this._searchContext = context;
        const label = context === 'tasks' ? 'Search tasks' : 'Search transactions';
        input.placeholder = `${label}...`;
        input.setAttribute('aria-label', label);
        button?.setAttribute('aria-label', label);
    }
}

// Initialize app when DOM is loaded
document.addEventListener('DOMContentLoaded', () => {
    if (window.DatePickerManager) {
        window.DatePickerManager.destroyAll();
    }

    window.app = new App();
    window.premiumModal = new PremiumModal();
    window.modalService = new ModalService();

    const router = new RouterService();
    window.appRouter = router;
    window.app.router = router;

    // Register feature modules with router for lifecycle management
    if (window.DashboardManager) router.registerRoute('dashboard', new DashboardManager());
    if (window.TransactionsManager) router.registerRoute('transactions', new TransactionsManager());
    if (window.RecurringTransactionsManager) router.registerRoute('recurring-transactions', new RecurringTransactionsManager());
    if (window.BudgetsManager) router.registerRoute('budgets', new BudgetsManager());
    if (window.GoalsManager) router.registerRoute('goals', new GoalsManager());
    if (window.TasksManager) {
        window.tasksManager = new TasksManager();
        router.registerRoute('tasks', window.tasksManager);
    }
    if (window.SavingsManager) router.registerRoute('savings', new SavingsManager());
    if (window.CategoriesManager) router.registerRoute('categories', new CategoriesManager());
    if (window.SubcategoriesManager) router.registerRoute('subcategories', new SubcategoriesManager());
    if (window.AnalysisManager) router.registerRoute('analysis', new AnalysisManager());
    if (window.ReportsManager) router.registerRoute('reports', new ReportsManager());
    if (window.SettingsManager) router.registerRoute('settings', new SettingsManager());
    if (window.NotificationsManager) router.registerRoute('notifications', new NotificationsManager());
    if (window.AccountDetailsManager) router.registerRoute('account-details', new AccountDetailsManager());
    if (window.AccountsManager) router.registerRoute('accounts', new AccountsManager());

    // Karobar Module
    if (window.KarobarManager) {
        const karobarMgr = new KarobarManager();
        router.registerRoute('karobar-overview', {
            onMount() { karobarMgr.currentPage = 'karobar-overview'; karobarMgr.onMount(); return karobarMgr.loadOverview(); },
            onUnmount() { karobarMgr.onUnmount(); }
        });
        router.registerRoute('karobar-people', {
            onMount() { karobarMgr.currentPage = 'karobar-people'; karobarMgr.onMount(); return karobarMgr.loadPeople(); },
            onUnmount() { karobarMgr.onUnmount(); }
        });
        router.registerRoute('karobar-person-profile', {
            routeQueryKeys: ['id'],
            onMount(routeContext) {
                karobarMgr.currentPage = 'karobar-person-profile';
                karobarMgr.onMount();
                const hashParts = window.location.hash.split('?');
                const params = routeContext?.query || new URLSearchParams(hashParts[1] || '');
                const pid = params.get('id');
                return karobarMgr.loadPersonProfile(parseInt(pid), routeContext);
            },
            onUnmount() { karobarMgr.cancelPersonProfileRequest(); karobarMgr.onUnmount(); }
        });
        router.registerRoute('karobar-transactions', {
            onMount() { karobarMgr.currentPage = 'karobar-transactions'; karobarMgr.onMount(); return karobarMgr.loadTransactions(); },
            onUnmount() { karobarMgr.onUnmount(); }
        });
        router.registerRoute('karobar-reports', {
            onMount() { karobarMgr.currentPage = 'karobar-reports'; karobarMgr.onMount(); return karobarMgr.loadReports(); },
            onUnmount() { karobarMgr.onUnmount(); }
        });
        router.registerRoute('karobar-credit-reports', {
            onMount() { karobarMgr.currentPage = 'karobar-credit-reports'; karobarMgr.onMount(); return karobarMgr.loadCreditReports(); },
            onUnmount() { karobarMgr.onUnmount(); }
        });
        router.registerRoute('karobar-ai-analysis', {
            onMount() { karobarMgr.currentPage = 'karobar-ai-analysis'; karobarMgr.onMount(); return karobarMgr.loadAIAnalysis(); },
            onUnmount() { karobarMgr.onUnmount(); }
        });
        window.karobarManager = karobarMgr;
    }

    // Expose globally for inline onclick handlers
    window.categoriesManager = router.routes.get('categories') || null;
    window.subcategoriesManager = router.routes.get('subcategories') || null;
    window.transactionsManager = router.routes.get('transactions') || null;
    window.recurringTransactionsManager = router.routes.get('recurring-transactions') || null;
    window.budgetsManager = router.routes.get('budgets') || null;
    window.goalsManager = router.routes.get('goals') || null;
    window.dashboardManager = router.routes.get('dashboard') || null;
    window.savingsManager = router.routes.get('savings') || null;
    window.accountsManager = router.routes.get('accounts') || null;
    window.reportsManager = router.routes.get('reports') || null;
    window.analysisManager = router.routes.get('analysis') || null;
    window.notificationsManager = router.routes.get('notifications') || null;

    router.init();

    const initializeNotifications = () => {
        const notifManager = router.routes.get('notifications');
        if (!notifManager) return;
        const wasBound = notifManager._dropdownBound;
        notifManager.setupBellDropdown();
        notifManager.startPolling(60000);
        if (wasBound) notifManager._loadDropdownNotifications();
    };

    window.addEventListener('auth:authenticated', () => {
        router.navigate(router.currentPage || 'dashboard', false);
        initializeNotifications();
    });

    window.addEventListener('auth:unauthenticated', () => {
        router.currentPage = 'dashboard';
        router.routes.get('notifications')?.stopPolling();
    });

    window.waitForAuth().then(() => {
        if (window.authManager?.isAuthenticated()) {
        const hash = window.location.hash.slice(1);
        const baseHash = hash.split('?')[0];
        const initialPage = (baseHash && router.routes.has(baseHash)) ? hash : 'dashboard';
        router.navigate(initialPage, false);

            initializeNotifications();
        }
    });
});
let connectivityStatusTimer = null;
let connectionWasOffline = !navigator.onLine;

function showConnectivityStatus(message, restored = false) {
    let status = document.getElementById('connectivity-status');
    if (!status) {
        status = document.createElement('div');
        status.id = 'connectivity-status';
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        Object.assign(status.style, {
            position: 'fixed',
            top: '1rem',
            left: '50%',
            transform: 'translateX(-50%)',
            zIndex: '10000',
            padding: '.65rem 1rem',
            borderRadius: '.75rem',
            color: '#ffffff',
            fontWeight: '700',
            fontSize: '.875rem',
            boxShadow: '0 8px 24px rgba(15, 23, 42, .2)'
        });
        document.body.appendChild(status);
    }

    clearTimeout(connectivityStatusTimer);
    status.textContent = message;
    status.style.background = restored ? '#059669' : '#b45309';
    status.hidden = false;

    if (restored) {
        connectivityStatusTimer = setTimeout(() => {
            status.hidden = true;
        }, 3000);
    }
}

window.addEventListener('offline', () => {
    connectionWasOffline = true;
    showConnectivityStatus("You're offline.");
});

window.addEventListener('online', () => {
    if (connectionWasOffline) {
        connectionWasOffline = false;
        const userId = window.authManager?.getCurrentUser()?.id;
        Promise.resolve(window.OfflineStorage?.countPendingActions(userId)).then(count => {
            const pendingText = count > 0
                ? `Connection restored — ${count} change${count === 1 ? '' : 's'} still waiting to sync.`
                : 'Connection restored.';
            showConnectivityStatus(pendingText, true);
        });
    }
});

if (!navigator.onLine) {
    showConnectivityStatus("You're offline.");
}

async function refreshPendingSyncStatus() {
    const userId = window.authManager?.getCurrentUser()?.id;
    const actions = userId !== undefined && userId !== null
        ? await window.OfflineStorage?.getPendingActions(userId) || []
        : [];
    const count = actions.length;
    const failedCount = actions.filter(action => ['failed', 'conflict'].includes(action.status)).length;
    let indicator = document.getElementById('pending-sync-status');

    if (count === 0) {
        indicator?.remove();
        return;
    }

    if (!indicator) {
        indicator = document.createElement('div');
        indicator.id = 'pending-sync-status';
        indicator.setAttribute('role', 'status');
        Object.assign(indicator.style, {
            position: 'fixed',
            right: '1rem',
            bottom: '1rem',
            zIndex: '9999',
            padding: '.65rem .9rem',
            borderRadius: '.75rem',
            color: '#78350f',
            background: '#fef3c7',
            border: '1px solid #f59e0b',
            fontWeight: '700',
            fontSize: '.875rem',
            boxShadow: '0 8px 24px rgba(15, 23, 42, .16)'
        });
        document.body.appendChild(indicator);
    }

    const syncState = window.SanIESync?.getSyncState?.() || {};
    const isSyncing = syncState.state === 'syncing';
    const message = isSyncing
        ? syncState.message
        : failedCount > 0
            ? `${failedCount} change${failedCount === 1 ? ' needs' : 's need'} attention`
            : `${count} change${count === 1 ? '' : 's'} waiting to sync`;
    indicator.style.display = 'flex';
    indicator.style.alignItems = 'center';
    indicator.style.gap = '.65rem';
    indicator.innerHTML = '';
    const label = document.createElement('span');
    label.textContent = message;
    indicator.appendChild(label);
    const syncableCount = actions.filter(action => action.status === 'pending' || action.status === 'syncing' || action.status === 'synced').length;
    if (navigator.onLine && syncableCount > 0) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = isSyncing ? 'Syncing…' : 'Sync now';
        button.disabled = isSyncing;
        Object.assign(button.style, {
            border: '1px solid #d97706', borderRadius: '.5rem', background: '#fff',
            color: '#92400e', fontWeight: '700', padding: '.25rem .55rem'
        });
        button.addEventListener('click', () => window.SanIESync?.syncPendingActions({ trigger: 'manual' }));
        indicator.appendChild(button);
    }
}

window.refreshPendingSyncStatus = refreshPendingSyncStatus;
window.addEventListener('offline:pending-changed', refreshPendingSyncStatus);
window.addEventListener('auth:authenticated', refreshPendingSyncStatus);
window.addEventListener('auth:unauthenticated', () => document.getElementById('pending-sync-status')?.remove());
window.addEventListener('sync:state', refreshPendingSyncStatus);
