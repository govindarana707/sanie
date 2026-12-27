/* Loaded only by the explicitly enabled loopback website provider. No public HTML includes this file. */
(() => {
    'use strict';
    if (!window.SANIE_LOCAL_PROVIDER || !['127.0.0.1','localhost'].includes(location.hostname)) return;
    const state = window.SANIE_LOCAL_PROVIDER;
    // Only concurrent reads are shared. Completed financial payloads are never cached.
    const pendingReads = new Map();
    // Short-lived cache strictly for category/subcategory reference lists; invalidated on mutations.
    const referenceCache = new Map();
    const REF_CACHE_TTL_MS = 60000;
    const isRefEndpoint = ep => /^\/(?:categories|subcategories)(?:\?|$)/.test(ep);
    const text = (id,value) => { const el=document.getElementById(id); if(el) el.textContent=value; };
    const amount = (value,currency='NPR') => {
        if (!/^-?\d+\.\d{2}$/.test(value)) throw new Error('Invalid canonical amount');
        const [whole,fraction]=value.split('.'); return `${currency==='NPR'?'Rs':currency} ${whole.replace(/\B(?=(\d{3})+(?!\d))/g,',')}.${fraction}`;
    };
    function status(message) {
        if(state.debug!==true){document.getElementById('dashboard-provider-status')?.remove?.();return;}
        let el=document.getElementById('dashboard-provider-status');
        if(!el) { el=document.createElement('div');el.id='dashboard-provider-status';el.className='alert alert-info';el.setAttribute('role','status');document.getElementById('dashboard-page').prepend(el); }
        el.textContent=message;
    }
    function readOnly() {
        document.querySelectorAll('#dashboard-page [onclick], #dashboard-page .view-all').forEach(el=>{el.removeAttribute('onclick');if(el.tagName==='BUTTON')el.disabled=true;el.setAttribute('aria-disabled','true');el.style.cursor='default';});
        // Quick Add is a capability-aware chooser, not a mutation. Keep its
        // trigger usable so it can truthfully expose only enabled canonical flows.
        const skipAdd=state.budget_writes_enabled===true?'#add-account-btn, #add-budget-btn':'#add-account-btn';
        document.querySelectorAll(`.quick-action-btn, #main-app button[id^="add-"]:not(${skipAdd}), #main-app button[id*="save"], #main-app button[id*="delete"]:not(#deleted-tasks-btn), #main-app button[id*="edit"]`).forEach(el=>{el.disabled=true;el.setAttribute('aria-disabled','true');});
    }
    function chartState(mode) {
        for(const id of ['incomeExpenseChart','categoryChart']) {
            const chart=document.getElementById(id),empty=document.getElementById(id+'-empty');
            chart.style.display='none';empty.style.display='flex';
            empty.querySelector('h4').textContent=mode==='loading'?'Loading chart…':mode==='expired'?'Sign-in required':mode==='error'?'Chart unavailable':id==='categoryChart'?'No Category Data':'No Transaction Data';
            empty.querySelector('p').textContent=mode==='empty'?'No matching canonical records in this period.':mode==='loading'?'Reading the selected period.':'Retry the period read or sign in again. No cached figures are shown.';
        }
    }
    window.SanIELocalWebsite = {
        authenticated:false,
        notificationReadStateEnabled:state.notification_read_state_enabled===true,
        categoryMetadataWritesEnabled:state.category_metadata_writes_enabled===true,
        categoryCreateWritesEnabled:state.category_create_writes_enabled===true,
        subcategoryCreateWritesEnabled:state.subcategory_create_writes_enabled===true,
        profileWritesEnabled:state.profile_writes_enabled===true,
        async profileMutation(input) {
            if(!this.profileWritesEnabled)throw new APIError('Profile edits are disabled.',{status:405});
            try {
            let response,result;
            try {response=await fetch('/sanie/backend/api/settings/profile',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({...input,csrf:state.csrf})});}
            catch {throw Object.assign(new Error('Profile outcome unknown. Read Settings before reviewing another edit.'),{status:503,code:'UNKNOWN_OUTCOME'});}
            try {result=await response.json();}catch {throw Object.assign(new Error('Profile outcome unknown.'),{status:503,code:'UNKNOWN_OUTCOME'});}
            if(response.ok&&(result.success!==true||result.data?.confirmed!==true))throw Object.assign(new Error('Profile outcome unknown.'),{status:503,code:'UNKNOWN_OUTCOME'});
            if(!response.ok)throw Object.assign(new Error('Profile edit was not confirmed.'),{status:response.status>=500?503:response.status,code:response.status>=500?'UNKNOWN_OUTCOME':result.code});
            return result;
            } finally {pendingReads.delete('/settings');}
        },
        async categoryMutation(input) {
            if(!(this.categoryMetadataWritesEnabled||(input?.action==='create'&&((this.categoryCreateWritesEnabled&&input.entity==='category')||(this.subcategoryCreateWritesEnabled&&input.entity==='subcategory')))))throw new APIError('This Category action is disabled.',{status:405});
            try {
            const prepared=await this.categoryRecovery('prepare',input);
            if(prepared.data?.request_id!==input.request_id||prepared.data?.phase!=='prepared')throw Object.assign(new Error('Review the saved request before continuing.'),{status:409,code:'RECOVERY_PENDING'});
            // No cancellation or automatic retry: a lost reply may follow a committed RPC.
            let response;
            try {response=await fetch('/sanie/backend/api/categories/mutate',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({...input,csrf:state.csrf})});}
            catch {throw Object.assign(new Error('Category outcome unknown. Retry the same saved intent.'),{status:503,code:'UNKNOWN_OUTCOME'});}
            let result;try{result=await response.json();}catch{throw Object.assign(new Error('Category outcome unknown.'),{status:503,code:'UNKNOWN_OUTCOME'});}
            if(response.ok&&(result.success!==true||result.data?.id!==input.id||!Number.isInteger(result.data?.version)||typeof result.data?.replayed!=='boolean'))throw Object.assign(new Error('Category outcome unknown.'),{status:503,code:'UNKNOWN_OUTCOME'});
            if(!response.ok)throw Object.assign(new Error('Category change was not confirmed.'),{status:response.status,code:result.code});
            return result;
            } finally {referenceCache.clear();for(const key of pendingReads.keys())if(/^\/(?:categories|subcategories)(?:[/?]|$)/.test(key))pendingReads.delete(key);}
        },
        async categoryRecovery(operation='inspect',input=null) {
            if(operation!=='inspect'&&!(this.categoryMetadataWritesEnabled||this.categoryCreateWritesEnabled||this.subcategoryCreateWritesEnabled))throw new APIError('Category changes are disabled.',{status:405});
            if(operation==='prepare'&&!this.categoryMetadataWritesEnabled&&!(input?.action==='create'&&((this.categoryCreateWritesEnabled&&input.entity==='category')||(this.subcategoryCreateWritesEnabled&&input.entity==='subcategory'))))throw new APIError('This Category action is disabled.',{status:405});
            let response,result;const body=operation==='prepare'?{operation,input,csrf:state.csrf}:{operation,request_id:input,confirm:true,csrf:state.csrf};
            try{response=await fetch('/sanie/backend/api/categories/recovery',{method:operation==='inspect'?'GET':'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},...(operation==='inspect'?{}:{body:JSON.stringify(body)})});result=await response.json();}
            catch{throw Object.assign(new Error('Recovery outcome unknown. Read the saved request before continuing.'),{status:503,code:'UNKNOWN_OUTCOME'});}
            if(!response.ok||result.success!==true)throw Object.assign(new Error('Category recovery unavailable.'),{status:response.status,code:result.code});
            if(operation==='replay'){referenceCache.clear();for(const key of pendingReads.keys())if(/^\/(?:categories|subcategories)(?:[/?]|$)/.test(key))pendingReads.delete(key);}
            return result;
        },
        async notificationReadState(id,isRead,version) {
            if(!this.notificationReadStateEnabled)throw new APIError('Notification changes are disabled.',{status:405});
            if(!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(id)||typeof isRead!=='boolean'||!Number.isSafeInteger(version)||version<1)throw new APIError('Invalid notification state.',{status:400});
            const response=await fetch('/sanie/backend/api/notifications/'+id+'/read-state',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({is_read:isRead,expected_version:version,csrf:state.csrf})});
            if(!response.ok)throw new APIError('Notification state was not confirmed.',{status:response.status});
            return response.json();
        },
        async authenticate(auth) {
            auth.handleLogin=async () => {
                if(auth._loginInProgress)return;
                const form=document.getElementById('login-form');
                const button=form.querySelector('button[type="submit"]');
                const password=document.getElementById('login-password');
                const email=document.getElementById('login-email');
                const error=document.getElementById('login-error');
                if(password&&!password.dataset.loginValidationBound){
                    password.dataset.loginValidationBound='true';
                    password.addEventListener('input',()=>{
                        if(password.getAttribute('aria-invalid')==='true'){
                            password.removeAttribute('aria-invalid');text('login-error','');error?.removeAttribute('role');
                        }
                    });
                }
                auth._loginInProgress=true;button.disabled=true;button.setAttribute('aria-busy','true');text('login-error','');
                try {
                    const response=await fetch('/sanie/backend/api/auth/login',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({email:email.value,password:password.value,csrf:state.csrf})});
                    let result;
                    try { result=await response.json(); }
                    catch { throw Object.assign(new Error('The sign-in response could not be read.'),{kind:'server'}); }
                    if(!response.ok) {
                        const invalidCredentials=result?.code==='INVALID_CREDENTIALS';
                        if(invalidCredentials){password.value='';password.setAttribute('aria-invalid','true');}
                        const message=invalidCredentials
                            ? 'Email or password is incorrect.'
                            : response.status===400?'Check your email and password, then try again.'
                            : response.status===419?'Your sign-in form expired. Reload the page and try again.'
                            : response.status===429?'Too many sign-in attempts. Please wait and try again.'
                            : response.status>=500?'Sign-in is temporarily unavailable. Please try again.'
                            : 'Unable to sign in right now. Please try again.';
                        text('login-error',message);
                        error?.setAttribute('role','alert');
                        return;
                    }
                    if(result?.success!==true){text('login-error','Unable to confirm sign-in. Please try again.');error?.setAttribute('role','alert');return;}
                    text('login-error','');
                    error?.removeAttribute('role');
                    for(const field of [email,password]){
                        field.setCustomValidity('');
                        field.classList.remove('is-invalid');
                        field.removeAttribute('aria-invalid');
                    }
                    // Hash-only navigation does not reload PHP's authenticated bootstrap.
                    window.history.replaceState(null,'','/sanie/frontend/index.html#dashboard');
                    location.reload();
                } catch(error) {
                    text('login-error',error?.kind==='server'?'Sign-in response unavailable. Please try again.':'Unable to connect to the sign-in service. Check your connection and try again.');
                    document.getElementById('login-error')?.setAttribute('role','alert');
                }
                finally {auth._loginInProgress=false;button.disabled=false;button.removeAttribute('aria-busy');}
            };
            for(const id of ['register-tab']) {const el=document.getElementById(id);if(el){el.disabled=true;el.setAttribute('aria-disabled','true');el.title='Unavailable in local Supabase mode';}}
            auth.handleRegister=auth.handleForgotPassword=auth.handleResetPassword=async () => {};
            const switchTab=auth.switchAuthTab.bind(auth);
            auth.switchAuthTab=tab=>{if(tab==='login')switchTab(tab);};
            auth.showRecoveryView=()=>{location.replace('/sanie/auth/forgot-password');};
            const recoveryLink=document.getElementById('forgot-password-link');if(recoveryLink){recoveryLink.disabled=false;recoveryLink.removeAttribute?.('aria-disabled');}
            if(!state.id){
                this.authenticated=false;auth.authState='UNAUTHENTICATED';auth.currentUser=null;
                window.history.replaceState(null,'','/sanie/frontend/index.html');
                auth.showAuthScreen();return;
            }
            // The server validated this identity before delivering the existing document.
            this.authenticated=true;auth.authState='AUTHENTICATED';
            auth.currentUser={id:state.id,first_name:state.first_name,last_name:state.last_name,email:state.email,avatar:null};
            auth.showMainApp();
            text('user-name',state.full_name||[state.first_name,state.last_name].filter(Boolean).join(' ')||'Your profile');
        },
        async logout() {
            const response=await fetch('/sanie/backend/api/auth/logout',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:state.csrf})});
            if(!response.ok) { status('Logout failed. Retry logout.');return; }
            this.authenticated=false;pendingReads.clear();referenceCache.clear();location.replace('/sanie/');
        },
        async request(endpoint,options={}) {
            if ((options.method||'GET')!=='GET' || !/^(?:\/settings$|\/notifications(?:$|\?[^#]*$|\/unread-count$)|\/recurring-transactions(?:$|\/[0-9a-f-]{36}$)|\/karobar(?:$|\?(?:[^#]*)$|\/(?:dashboard|reports|snapshot)(?:\?(?:[^#]*)|)$|\/[0-9a-f-]{36}$)|\/people(?:$|\?(?:[^#]*)$|\/[0-9a-f-]{36}(?:\/ledger)?(?:\?(?:[^#]*)|)$)|\/tasks(?:$|\/deleted$|\/[0-9a-f-]{36}$)|\/goals(?:$|\/[0-9a-f-]{36}(?:\/contributions)?$)|\/budgets(?:\?|$)|\/categories(?:\?|$)|\/categories\/[0-9a-f-]{36}$|\/subcategories(?:\?|$)|\/accounts\/overview(?:\?|$)|\/dashboard(?:\?|$)|\/transactions\/recovery$|\/transactions\/query(?:\?|$)|\/transactions\/[0-9a-f-]{36}$)/.test(endpoint))
                throw new APIError('Unsupported in local read-only Supabase mode.',{status:405,code:'READ_ONLY'});
            // Budgets retains its separate migration's existing request lifecycle.
            const scoped=!endpoint.startsWith('/budgets');
            const cacheable=isRefEndpoint(endpoint);
            if(cacheable){const hit=referenceCache.get(endpoint);if(hit&&Date.now()-hit.ts<REF_CACHE_TTL_MS)return structuredClone(hit.data);if(hit)referenceCache.delete(endpoint);}
            const signal=options.signal||(scoped?window.appRouter?._routeController?.signal:undefined);
            if(signal?.aborted)throw new DOMException('Route ended','AbortError');
            let entry=scoped?pendingReads.get(endpoint):null;
            if(!entry||entry.signal!==signal){
                entry={signal};
                entry.promise=(async()=>{
                    const response=await fetch('/sanie/backend/api'+endpoint,{credentials:'same-origin',cache:'no-store',signal});
                    if(!response.ok) throw new APIError(response.status===401?'Session expired. Reload the existing website to sign in.':'Supabase reads unavailable.',{status:response.status});
                    const payload=await response.json();
                    if(cacheable&&payload?.success===true)referenceCache.set(endpoint,{ts:Date.now(),data:payload});
                    return payload;
                })().finally(()=>{if(pendingReads.get(endpoint)===entry)pendingReads.delete(endpoint);});
                if(scoped)pendingReads.set(endpoint,entry);
            }
            // Each consumer owns its result; one manager cannot mutate another's rows.
            return structuredClone(await entry.promise);
        },
        financialDataChanged() {
            // A read started before the commit must never be shared by a refresh.
            pendingReads.clear();
            referenceCache.clear();
            const manager=window.dashboardManager;
            if(manager){manager._supabaseDashboardController?.abort();manager._supabaseDashboardEpoch=(manager._supabaseDashboardEpoch||0)+1;manager._isLoading=false;}
            document.dispatchEvent(new CustomEvent('app:data-changed',{detail:{source:'supabase-transactions'}}));
        },
        async loadDashboard(manager) {
            const {startDate,endDate}=manager.getPeriodDates();
            const key=startDate+'|'+endDate;
            if(manager._isLoading&&manager._supabaseDashboardKey===key)return;
            manager._supabaseDashboardController?.abort();
            const controller=manager._supabaseDashboardController=new AbortController();
            const epoch=manager._supabaseDashboardEpoch=(manager._supabaseDashboardEpoch||0)+1;
            manager._supabaseDashboardKey=key;
            manager._isLoading=true; manager.showLoading(true);status('Loading canonical Supabase data · Read-only');
            chartState('loading');
            for(const id of ['stat-savings','stat-receivable','stat-payable','stat-net-worth','health-score']) text(id,'Unavailable');
            text('recent-transactions-list','Loading recent transactions…');
            for(const id of ['budget-list','goal-list','income-sources-list'])text(id,'Unavailable: Supabase read contract not yet mapped.');
            try {
                const response=await this.request('/dashboard?'+new URLSearchParams({start_date:startDate,end_date:endDate}),{signal:controller.signal});
                if(controller.signal.aborted||epoch!==manager._supabaseDashboardEpoch)return;
                const data=response.data;
                manager.updateStatistics(data.statistics,data.today_statistics,data.total_balance,null);
                for (const [id,value] of Object.entries({'stat-balance':data.total_balance,'stat-income':data.statistics.total_income,'stat-expense':data.statistics.total_expense,'stat-today-expense':data.today_statistics.total_expense})) text(id,amount(value));
                for(const id of ['stat-savings','stat-receivable','stat-payable','stat-net-worth','health-score']) text(id,'Unavailable');
                text('health-status','Supabase contract not yet mapped');text('stat-savings-change','Goal assets not yet mapped');
                for(const id of ['stat-receivable-change','stat-payable-change','stat-net-worth-change'])text(id,'Not yet mapped');
                manager.updateAccountsOverview(data.accounts_overview);
                document.querySelectorAll('#accounts-grid .account-card').forEach((card,i)=>{
                    const account=data.accounts_overview[i];card.dataset.accountId=account.id;card.removeAttribute('onclick');card.style.cursor='default';
                    card.querySelector('.account-card-balance-value').textContent=amount(account.balance,account.currency);
                    card.querySelector('.account-card-view').textContent='Statement unavailable · Read-only';
                });
                if(!data.accounts_overview.length) { const grid=document.getElementById('accounts-grid');grid.textContent='No active accounts for this Supabase user.'; }
                manager.updateRecentTransactions(data.recent_transactions);
                const recent=data.recent_transactions.slice(0,5);
                document.querySelectorAll('#recent-transactions-list .transaction-item').forEach((item,i)=>{
                    const tx=recent[i];
                    item.dataset.transactionId=tx.id;item.dataset.transactionType=tx.type;item.dataset.recordState=tx.record_state;
                    item.dataset.version=String(tx.version);item.dataset.accountId=tx.account_id||'';
                    item.dataset.categoryId=tx.category_id||'';item.dataset.subcategoryId=tx.subcategory_id||'';
                    item.dataset.fromAccountId=tx.from_account_id||'';item.dataset.toAccountId=tx.to_account_id||'';
                    const label=tx.type.replaceAll('_',' ');
                    item.querySelector('.transaction-description').textContent=tx.description||tx.category_name||label;
                    const account=tx.type==='transfer'?[tx.from_account_name,tx.to_account_name].filter(Boolean).join(' → '):tx.account_name;
                    item.querySelector('.transaction-category').textContent=tx.category_name||label;
                    item.title=[label,tx.category_name,tx.subcategory_name,account,'Live'].filter(Boolean).join(' · ');
                    // Keep the existing two-column row readable with long canonical names/amounts.
                    item.querySelector('.transaction-details').style.flex='1 1 0';
                    item.querySelector('.transaction-details').style.overflow='hidden';
                    item.querySelector('.transaction-amount-wrapper').style.flex='0 0 auto';
                    const sign=tx.type==='income'?'+ ':tx.type==='expense'?'- ':'';
                    item.querySelector('.transaction-amount').textContent=sign+(tx.currency?amount(tx.amount,tx.currency):tx.amount);
                    if(!['income','expense'].includes(tx.type)) {
                        item.querySelector('.transaction-amount').className='transaction-amount';
                        item.querySelector('.transaction-icon').className='transaction-icon';
                        item.querySelector('.transaction-icon i').className='bi '+(tx.type==='transfer'?'bi-arrow-left-right':'bi-bullseye');
                    }
                    item.querySelector('.transaction-date').textContent=Formatters.date(tx.date);
                });
                if(!recent.length) {
                    const list=document.getElementById('recent-transactions-list');
                    list.querySelector('h4').textContent='No Transactions in This Period';
                    list.querySelector('p').textContent='No live Supabase transactions match the selected dates.';
                }
                for(const id of ['budget-list','goal-list','income-sources-list'])text(id,'Unavailable: Supabase read contract not yet mapped.');
                chartState('empty');
                if(window.ApexCharts && window.ChartService) {
                    if(!ChartService.instances.has('#incomeExpenseChart')||!ChartService.instances.has('#categoryChart'))manager.initCharts();
                    const chartData={...data,expense_breakdown:data.expense_breakdown.map(row=>({...row,
                        category_name:Formatters.escapeHTML(row.category_name),category_color:row.category_color?Formatters.safeColor(row.category_color,null):null}))};
                    manager.updateCharts(chartData);
                    // ApexCharts coordinates use Numbers; all money aggregation and tooltip values stay exact strings.
                    ChartService.updateOptions('#incomeExpenseChart',{tooltip:{y:{formatter:(_value,{seriesIndex,dataPointIndex})=>amount(data.monthly_data[dataPointIndex][seriesIndex===0?'income':'expense'])}}});
                    ChartService.updateOptions('#categoryChart',{tooltip:{y:{formatter:(_value,{seriesIndex,dataPointIndex})=>amount(data.expense_breakdown[dataPointIndex>=0?dataPointIndex:seriesIndex].total_amount)}}});
                } else chartState('error');
                status('Local Supabase provider · '+(state.transaction_capabilities?.create===true?(state.transaction_capabilities?.transfer===true?'Income/Expense and transfer creation enabled':'Income/Expense creation enabled'):'Read-only')+' · Unmapped metrics unavailable · No MySQL fallback'
                    +(data.uncategorized_expense!=='0.00'?` · Category chart excludes uncategorized expenses: ${amount(data.uncategorized_expense)}`:''));
                manager._hasRendered=true; readOnly();
            } catch(error) {
                if(error.name==='AbortError'||epoch!==manager._supabaseDashboardEpoch)return;
                for(const id of ['stat-balance','stat-income','stat-expense','stat-today-expense'])text(id,'Unavailable');
                document.getElementById('accounts-grid').replaceChildren();
                text('recent-transactions-list',error.status===401?'Session expired. Sign in again to read transactions.':'Recent transactions unavailable. No cached or MySQL records are displayed.');
                chartState(error.status===401?'expired':'error');
                status(error.status===401?'Session expired. Open /pilot/login to sign in again.':'Supabase reads unavailable. Change/reselect the period to retry. No cached or MySQL data is used.');
            } finally {if(epoch===manager._supabaseDashboardEpoch){manager._isLoading=false;manager.showLoading(false);readOnly();}}
        }
    };
    document.addEventListener('click',event=>{
        const control=event.target.closest('[data-page], .quick-action-btn, #quick-add-btn, #profile-btn');
        if(control?.id==='quick-add-btn') return;
        if(control?.matches('#notif-page-pagination .notif-page-btn')) return;
        if(control && !['dashboard','settings','notifications','recurring-transactions','transactions','accounts','categories','budgets','goals','tasks','karobar-overview','karobar-people','karobar-person-profile','karobar-transactions','karobar-reports','karobar-credit-reports','karobar-ai-analysis'].includes(control.dataset.page) && !['mobile-sidebar-toggle','profile-btn'].includes(control.id)) {event.preventDefault();event.stopImmediatePropagation();status('This feature is not yet mapped in read-only Supabase mode.');}
    },true);
    document.addEventListener('submit',event=>{
        // Let the existing login form's submit listener reach the isolated Auth adapter.
        // All financial forms remain blocked; login is not a financial mutation.
        if(event.target===document.getElementById('login-form'))return;
        if(['karobar-person-form','karobar-tx-form'].includes(event.target.id)&&Object.values(window.SANIE_LOCAL_PROVIDER?.karobar_capabilities||{}).some(Boolean))return;
        if(event.target.id==='canonical-transaction-form'&&Object.values(window.SANIE_LOCAL_PROVIDER?.transaction_capabilities||{}).some(Boolean))return;
        if(['canonical-budget-form','budget-excel-import-form'].includes(event.target.id)&&state.budget_writes_enabled===true)return;
        if(window.SanIELocalWebsite.profileWritesEnabled&&event.target.id==='profile-form')return;
        if((window.SanIELocalWebsite.categoryMetadataWritesEnabled&&['category-form','subcategory-form'].includes(event.target.id))||(window.SanIELocalWebsite.categoryCreateWritesEnabled&&event.target.id==='category-form')||(window.SanIELocalWebsite.subcategoryCreateWritesEnabled&&event.target.id==='subcategory-form'))return;
        event.preventDefault();event.stopImmediatePropagation();status('Writes are disabled in local Supabase mode.');
    },true);
    window.addEventListener('pageshow',event=>{if(event.persisted){event.stopImmediatePropagation();location.reload();}},true);
    document.addEventListener('DOMContentLoaded',()=>{
        const unmountDashboard=DashboardManager.prototype.onUnmount;
        DashboardManager.prototype.onUnmount=function(){
            this._supabaseDashboardEpoch=(this._supabaseDashboardEpoch||0)+1;
            this._supabaseDashboardController?.abort();this._isLoading=false;this._reloadPending=false;
            return unmountDashboard.call(this);
        };
        const navigate=RouterService.prototype.navigate;
        RouterService.prototype.navigate=function(page,...args){
            if(!window.SanIELocalWebsite.authenticated){window.history.replaceState(null,'','/sanie/frontend/index.html');return Promise.resolve(false);}
            if(!['dashboard','settings','notifications','recurring-transactions','transactions','accounts','categories','budgets','goals','tasks','karobar-overview','karobar-people','karobar-person-profile','karobar-transactions','karobar-reports','karobar-credit-reports','karobar-ai-analysis'].includes(page.split('?')[0])){status('This read contract is not yet supported.');page='dashboard';}return navigate.call(this,page,...args);
        };
        readOnly();
    });
})();
