/* Only injected by the explicitly enabled, loopback Supabase website router. */
(() => {
    'use strict';
    const local=window.SanIELocalWebsite;
    if(!local)return;
    local.transactionServerSort=true;
    const text=(id,value)=>{const el=document.getElementById(id);if(el)el.textContent=value;};
    local.transactionAmount=value=>{
        if(typeof value!=='string'||!/^\d+\.\d{2}$/.test(value))throw new Error('Invalid canonical amount');
        const [whole,fraction]=value.split('.');return whole.replace(/\B(?=(\d{3})+(?!\d))/g,',')+'.'+fraction;
    };
    local.transactionSummary=summary=>{
        for(const [id,key] of [['tx-total-income','total_income'],['tx-total-expense','total_expense'],['tx-net-flow','net_cash_flow']]){
            const value=summary?.[key];text(id,value===undefined?'Unavailable':(value.startsWith('-')?'− ':'')+'Rs '+local.transactionAmount(value.replace(/^-/,'')));
        }
        text('tx-total-count',summary?String(summary.transaction_count):'Unavailable');
        const net=document.getElementById('tx-net-flow');if(net)net.style.color=summary?.net_cash_flow?.startsWith('-')?'#EF4444':'#10B981';
    };
    function lock(manager=window.transactionsManager){
        document.querySelectorAll('#transactions-page .tx-btn-edit,#transactions-page .tx-btn-delete,#transactions-page [data-tx-edit],#transactions-page [data-tx-delete],#transactions-page .tx-select-row,#transactions-page #tx-select-all,#transactions-page #add-transaction-btn,#transactions-page #import-btn,#transactions-page #export-btn,#transactions-page #tx-bulk-actions button').forEach(el=>{el.disabled=true;el.setAttribute('aria-disabled','true');el.title='Unavailable in Supabase read-only mode';});
        const scope=document.getElementById('tx-scope-filter');if(scope){scope.disabled=true;scope.title='Standalone Karobar and scope classification not mapped';}
        document.querySelectorAll('#transactions-page a[href$="transaction.php"]').forEach(el=>{el.href='#transactions';el.setAttribute('aria-disabled','true');el.setAttribute('tabindex','-1');el.classList.add('disabled');el.title='Use this canonical transaction list; the separate legacy ledger is unavailable.';});
        const caps=window.SANIE_LOCAL_PROVIDER?.transaction_capabilities||{},ready=!!manager?._supabaseTransactionOptions;
        const add=document.getElementById('add-transaction-btn');if(add){add.disabled=!(ready&&(caps.create||caps.transfer));add.setAttribute('aria-disabled',String(add.disabled));add.title=add.disabled?'Transaction writes pending hosted verification':'New transaction';}
        for(const action of ['edit','delete'])for(const el of document.querySelectorAll('#transactions-page .tx-btn-'+action+',#transactions-page [data-tx-'+action+']')){
            const id=el.dataset.txId||el.dataset.txEdit||el.dataset.txDelete,row=manager?.transactions?.find(r=>r.id===id),transfer=row?.type==='transfer';
            const correction=manager?._supabaseTransactionOptions?.transfer_correction_capabilities||{};
            const allowed=transfer?correction[action==='edit'?'transfer_update':'transfer_delete']&&row?.transfer_correctable===true:caps[action==='edit'?'update':'delete']&&row?.ordinary_editable===true;
            el.disabled=!(ready&&allowed);el.setAttribute('aria-disabled',String(el.disabled));el.title=el.disabled?(transfer?'Transfer '+(action==='edit'?'editing':'deletion')+' awaits verified backend and hosted acceptance; linked fees remain unsupported.':'This linked transaction action is unavailable'):action==='delete'?'Soft-delete and restore ledger balances':'Edit transaction';
        }
    }
    // Keep row actions working when DataTables replaces/rebuilds its tbody.
    // The core manager also binds at tbody level; stop bubbling here so a
    // click handled by this stable page-level delegate cannot submit twice.
    document.addEventListener('click',event=>{
        const button=event.target.closest?.('#transactions-page .tx-btn-delete, #transactions-page [data-tx-delete]');
        if(!button||button.disabled)return;
        const id=button.dataset.txId||button.dataset.txDelete;
        if(!id||!window.transactionsManager?.deleteTransaction)return;
        event.preventDefault();event.stopImmediatePropagation();
        window.transactionsManager.deleteTransaction(id);
    },true);
    function notice(message){
        let el=document.getElementById('transactions-provider-status');
        if(!el){el=document.createElement('div');el.id='transactions-provider-status';el.className='alert alert-info';el.setAttribute('role','status');document.getElementById('transactions-page').prepend(el);}
        el.textContent=message;el.hidden=!message;
    }
    local.loadTransactions=async(manager,page=1)=>{
        const epoch=manager._supabaseReadEpoch=(manager._supabaseReadEpoch||0)+1;
        manager._supabaseTransactionOptions=null;
        manager.transactions=[];manager.pagination=null;manager.authoritativeSummary=null;manager.selectedIds.clear();manager._renderSummary(null);
        manager.currentPage=Math.max(1,Number(page)||1);manager._renderAccountFilter();
        const skeleton=document.getElementById('tx-loading-skeleton'),wrapper=document.getElementById('tx-table-wrapper');
        if(skeleton)skeleton.style.display='';if(wrapper){wrapper.hidden=true;wrapper.style.display='none';}
        manager._renderTable();manager._renderServerPagination();
        const mobile=document.getElementById('tx-mobile-cards');if(mobile)mobile.style.display='none';
        notice('Loading canonical transactions · Read-only');lock();
        try{
            const data=await manager._transactionPage(manager.filters,manager.currentPage,manager.pageSize);
            if(epoch!==manager._supabaseReadEpoch)return;
            manager.transactions=data.transactions;manager.pagination=data.pagination;manager.authoritativeSummary=data.summary;manager._supabaseTransactionOptions=data.options||null;
            manager.selectedIds.clear();manager._renderSummary(data.summary);manager._renderTable();manager._renderServerPagination();
            notice(data.pagination.total_rows?'':'No transactions match these filters.');
        }catch(error){
            if(error.name==='AbortError'||epoch!==manager._supabaseReadEpoch)return;
            manager.transactions=[];manager.pagination=null;manager.authoritativeSummary=null;manager._supabaseTransactionOptions=null;manager.selectedIds.clear();
            manager._renderSummary(null);manager._renderTable();manager._renderServerPagination();
            notice(error.status===401?'Session expired. Reload this page and sign in.':error.status===405?'This filter or currency contract is unsupported. Clear filters or reload.':'Transaction read failed. Retry search or reload; no cached or MySQL records are shown.');
        }finally{if(epoch===manager._supabaseReadEpoch){if(skeleton)skeleton.style.display='none';if(wrapper){wrapper.hidden=false;wrapper.style.display='';}lock(manager);local.transactionFilters?.(manager);}}
    };
    document.addEventListener('DOMContentLoaded',()=>{
        const unmount=TransactionsManager.prototype.onUnmount;
        TransactionsManager.prototype.onUnmount=function(){this._supabaseReadEpoch=(this._supabaseReadEpoch||0)+1;return unmount.call(this);};
        const order=window.$?.fn?.dataTable?.ext?.type?.order;
        if(order){
            const cents=value=>BigInt(String(value).replace('.',''));
            order['sanie-money-asc']=(a,b)=>cents(a)<cents(b)?-1:cents(a)>cents(b)?1:0;
            order['sanie-money-desc']=(a,b)=>cents(a)>cents(b)?-1:cents(a)<cents(b)?1:0;
        }
        for(const method of ['_openForm','editTransaction','deleteTransaction','bulkDeleteSelected','showImportModal','exportCSV'])TransactionsManager.prototype[method]=function(){notice('This action is unavailable in Supabase read-only mode.');};
        const render=TransactionsManager.prototype._renderMobileCards;
        TransactionsManager.prototype._renderMobileCards=function(...args){const result=render.apply(this,args);lock();return result;};
        lock();
    });
})();

/* Read-only reporting uses the same owner-validated canonical query as the list. */
(()=>{
 'use strict';const local=window.SanIELocalWebsite;if(!local)return;
 const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const cents=value=>{if(typeof value!=='string'||!/^\d+\.\d{2}$/.test(value))throw new Error('Invalid report amount');return BigInt(value.replace('.',''));};
 const decimal=value=>(value<0n?'-':'')+(value<0n?-value:value)/100n+'.'+String((value<0n?-value:value)%100n).padStart(2,'0');
 const money=value=>'Rs '+esc(value.startsWith('-')?'-'+local.transactionAmount(value.slice(1)):local.transactionAmount(value));
 local.transactionReportData=async(manager,filters)=>{
  const first=await manager._transactionPage(filters,1,200),rows=[...first.transactions],ids=new Set(rows.map(r=>r.id));
  const signature=data=>JSON.stringify([data.summary,data.pagination.total_rows,data.pagination.total_pages,data.options?.data_generation]);
  for(let page=2;page<=first.pagination.total_pages;page++){
   const next=await manager._transactionPage(filters,page,200);
   if(signature(next)!==signature(first))throw new Error('Transactions changed while preparing the report. Please refresh.');
   for(const row of next.transactions){if(ids.has(row.id))throw new Error('Transactions changed while preparing the report. Please refresh.');ids.add(row.id);rows.push(row);}
  }
  let income=0n,expense=0n;const categories=new Map(),types=new Map();
  for(const row of rows){const amount=cents(row.amount);if(row.type==='income')income+=amount;if(row.type==='expense')expense+=amount;
   const add=(map,key,label)=>{const entry=map.get(key)||{label,count:0,amount:0n};entry.count++;entry.amount+=amount;map.set(key,entry);};
   add(types,row.type,row.type.replaceAll('_',' '));add(categories,JSON.stringify([row.type,row.category_id]),(row.category_name||'Uncategorized')+' · '+row.type.replaceAll('_',' '));
  }
  if(ids.size!==rows.length||rows.length!==first.summary.transaction_count||rows.length!==first.pagination.total_rows||decimal(income)!==first.summary.total_income||decimal(expense)!==first.summary.total_expense||decimal(income-expense)!==first.summary.net_cash_flow)throw new Error('Incomplete or changed transaction report. Please refresh.');
  return {...first,transactions:rows,categories:[...categories.values()],types:[...types.values()]};
 };
 local.transactionReportHTML=(data,filters)=>{
  const summary=data.summary;
  const breakdown=(title,entries)=>`<h3 class="h6 mt-4">${title}</h3><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Group</th><th>Count</th><th>Recorded amount</th></tr></thead><tbody>${entries.map(e=>`<tr><td>${esc(e.label)}</td><td>${e.count}</td><td>${money(decimal(e.amount))}</td></tr>`).join('')}</tbody></table></div>`;
  return `<article class="tx-report"><h2 class="h4">SanIE Transaction Report</h2><p>${esc(filters.start_date||'Beginning')} – ${esc(filters.end_date||'Present')}</p><p class="small text-muted">Canonical ledger · NPR · ${esc(data.options?.accounts?.find(a=>a.id===filters.account_id)?.name||'All accounts')}<br>Applied filters: ${esc([filters.search?'Search: '+filters.search:'',filters.type?'Type: '+filters.type.replaceAll('_',' '):'',filters.category_id?'Category: '+(data.options?.categories?.find(c=>c.id===filters.category_id)?.name||'Selected category'):'',filters.subcategory_id?'Selected subcategory':''].filter(Boolean).join(' · ')||'All transaction types and categories')}</p><div class="row g-2">${[['Income',summary.total_income],['Expense',summary.total_expense],['Net cash flow',summary.net_cash_flow],['Transaction count',null]].map(([label,value])=>`<div class="col-6 col-md-3"><div class="card p-3 h-100"><span class="small text-muted">${label}</span><strong>${value===null?summary.transaction_count:money(value)}</strong></div></div>`).join('')}</div>${data.transactions.length?'':'<p class="alert alert-info mt-3">No transactions match these filters.</p>'}${breakdown('Category breakdown',data.categories)}${breakdown('Transaction type breakdown',data.types)}<p class="small text-muted">Breakdown amounts are grouped recorded amounts. Transfers and goal contributions are excluded from income, expense and net cash flow.</p><h3 class="h6 mt-4">Detailed transactions</h3><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Type</th><th>Category</th><th>Account</th><th>Description</th><th>Amount</th></tr></thead><tbody>${data.transactions.map(r=>`<tr><td>${esc(r.date)}</td><td>${esc(r.type.replaceAll('_',' '))}</td><td>${esc(r.category_name||'Uncategorized')}${r.subcategory_name?' / '+esc(r.subcategory_name):''}</td><td>${esc(r.type==='transfer'?[r.from_account_name,r.to_account_name].filter(Boolean).join(' → '):r.account_name)}</td><td>${esc(r.description)}</td><td>${money(r.amount)}</td></tr>`).join('')}</tbody></table></div><p class="small text-muted">Generated ${esc(new Date().toLocaleString('en-GB',{timeZone:'Asia/Kathmandu'}))} (Kathmandu)</p></article>`;
 };
 document.addEventListener('DOMContentLoaded',()=>{
  TransactionsManager.prototype.showReportModal=function(){
   const manager=this,base=Object.fromEntries(['scope','type','category_id','subcategory_id','search'].filter(k=>typeof this.filters[k]==='string').map(k=>[k,this.filters[k]]));
   const today=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Kathmandu',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
   let busy=false,alive=true,accountsReady=false;
   window.modalService.open({title:'Report Generator',subtitle:'Canonical transactions · NPR · Kathmandu time',saveText:'Generate Report',bodyHTML:`<form id="pdf-report-form"><label for="pdf-period" class="form-label">Reporting period</label><select id="pdf-period" class="form-select mb-3">${['daily','weekly','monthly','yearly','overall','custom'].map(p=>`<option value="${p}" ${p==='monthly'?'selected':''}>${p[0].toUpperCase()+p.slice(1)}</option>`).join('')}</select><div id="pdf-date-wrap" class="mb-3"><label for="pdf-date" class="form-label">Date (weekly: Monday–Sunday)</label><input id="pdf-date" class="form-control" type="date" value="${today}" required></div><div id="pdf-month-wrap" class="mb-3"><label for="pdf-month" class="form-label">Month and year</label><input id="pdf-month" class="form-control" type="month" value="${today.slice(0,7)}" required></div><div id="pdf-year-wrap" class="mb-3"><label for="pdf-year" class="form-label">Year</label><input id="pdf-year" class="form-control" type="number" min="1000" max="9999" step="1" value="${today.slice(0,4)}" required></div><div id="pdf-custom-wrap" class="row g-2 mb-3"><div class="col-6"><label for="pdf-from" class="form-label">From</label><input id="pdf-from" class="form-control" type="date" value="${today}" required></div><div class="col-6"><label for="pdf-to" class="form-label">To</label><input id="pdf-to" class="form-control" type="date" value="${today}" required></div></div><label for="pdf-account" class="form-label">Account</label><select id="pdf-account" class="form-select mb-3"><option value="">All accounts</option>${(manager._supabaseTransactionOptions?.accounts||[]).map(a=>`<option value="${esc(a.id)}">${esc(a.name)}</option>`).join('')}</select><p class="small text-muted">Current search, category and type filters are retained: ${esc([base.search?'Search: '+base.search:'',base.type?'Type: '+base.type:'',base.category_id?'Selected category':'',base.subcategory_id?'Selected subcategory':''].filter(Boolean).join(' · ')||'All types and categories')}.</p><p id="pdf-report-status" role="status" aria-live="polite" class="small"></p></form>`,onSave:()=>generate()});
   for(const id of ['modal-reset-btn','modal-draft-btn']){const b=document.getElementById(id);if(b)b.style.display='none';}
   const dialog=document.getElementById('appModal')?.querySelector?.('.modal-dialog'),previousWidth=dialog?.style.maxWidth;if(dialog)dialog.style.maxWidth='560px';
   const get=id=>document.getElementById(id),status=get('pdf-report-status'),save=get('modal-save-btn');
   get('pdf-period').value='monthly';get('pdf-date').value=today;get('pdf-month').value=today.slice(0,7);get('pdf-year').value=today.slice(0,4);get('pdf-from').value=get('pdf-to').value=today;
   get('pdf-account').value=manager.filters.account_id||'';
   const update=()=>{const p=get('pdf-period').value;for(const [name,show]of Object.entries({date:p==='daily'||p==='weekly',month:p==='monthly',year:p==='yearly',custom:p==='custom'})){const wrap=get('pdf-'+name+'-wrap');wrap.hidden=!show;wrap.querySelectorAll('input').forEach(i=>i.disabled=!show);}status.textContent='';};get('pdf-period').addEventListener('change',update);update();
   const generate=async()=>{
    if(busy||!accountsReady)return;if(!get('pdf-report-form').reportValidity()){status.textContent='Check the selected dates.';return;}
    const period=get('pdf-period').value,input={...base,period,account_id:get('pdf-account').value};
    if(['daily','weekly'].includes(period))input.date=get('pdf-date').value;if(period==='monthly')input.month=get('pdf-month').value;if(period==='yearly')input.year=get('pdf-year').value;
    if(period==='custom'){input.from=get('pdf-from').value;input.to=get('pdf-to').value;if(input.from>input.to){status.textContent='From must be on or before To.';return;}}
    const preview=window.open('about:blank','_blank');if(!preview){status.textContent='Allow pop-ups to open your PDF, then try again.';return;}preview.opener=null;
    busy=true;save.disabled=true;save.setAttribute('aria-busy','true');status.textContent='Generating your PDF…';
    try{const response=await fetch('/sanie/backend/api/transactions/report.pdf',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({...input,csrf:window.SANIE_LOCAL_PROVIDER.csrf})});if(!response.ok)throw Error(response.status===401||response.status===419?'Session expired. Sign in again.':response.status===400?'Check the dates and filters.':response.status===409?'The ledger changed. Refresh and generate again.':'Unable to generate this report. Please try again.');if(!(response.headers.get('Content-Type')||'').startsWith('application/pdf'))throw Error('The server did not return a PDF.');const blob=await response.blob();if(await blob.slice(0,5).text()!=='%PDF-')throw Error('The PDF response is invalid.');if(preview.closed)throw Error('The PDF tab was closed. Generate again to reopen it.');const url=URL.createObjectURL(blob);preview.location.replace(url);window.setTimeout(()=>URL.revokeObjectURL(url),300000);if(alive)status.textContent='PDF opened in a new tab.';}
    catch(error){preview.close();if(alive)status.textContent=error.message||'Unable to generate the PDF.';}
    finally{busy=false;if(alive){save.disabled=false;save.setAttribute('aria-busy','false');}}
   };
   get('pdf-report-form').onsubmit=e=>{e.preventDefault();generate();};window.modalService.onCleanup(()=>{alive=false;if(dialog)dialog.style.maxWidth=previousWidth;});
   save.disabled=true;get('pdf-account').disabled=true;status.textContent='Loading authenticated accounts…';
   manager._transactionPage({scope:'all'},1,1).then(data=>{if(!alive)return;const accounts=data.options?.accounts;if(!Array.isArray(accounts))throw Error('Account data is unavailable.');const selected=manager.filters.account_id||'';if(selected&&!accounts.some(a=>a.id===selected))throw Error('The selected account is unavailable. Refresh your ledger.');get('pdf-account').innerHTML='<option value="">All accounts</option>'+accounts.map(a=>`<option value="${esc(a.id)}">${esc(a.name)}</option>`).join('');get('pdf-account').value=selected;accountsReady=true;get('pdf-account').disabled=false;save.disabled=false;status.textContent='Ready to generate a PDF.';}).catch(error=>{if(alive)status.textContent=error.message||'Could not load authenticated accounts. Reopen Report to retry.';});
  };
 });
})();


/* Transaction-only forms, filters and manual outcome recovery. Gates default OFF. */
(()=>{
 'use strict';const local=window.SanIELocalWebsite;if(!local)return;
 const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const caps=()=>({...window.SANIE_LOCAL_PROVIDER?.transaction_capabilities,...window.transactionsManager?._supabaseTransactionOptions?.transfer_correction_capabilities});
 local.transactionInputAmount=(value,allowZero=false)=>{if(typeof value!=='string'||!/^(?:0|[1-9]\d{0,12})(?:\.\d{1,2})?$/.test(value))throw new Error('Enter an exact amount with at most two decimals.');const [whole,fraction='']=value.split('.'),cents=BigInt(whole)*100n+BigInt(fraction.padEnd(2,'0'));if(!allowZero&&cents===0n)throw new Error('Enter a positive amount.');return whole+'.'+fraction.padEnd(2,'0');};
 local.transferCorrectionPreview=(row,input,accounts)=>{
  if(row?.type!=='transfer'||row.transfer_correctable!==true||!Number.isSafeInteger(row.version)||row.version<1)throw new Error('Only standalone zero-fee Transfers can be corrected.');
  const deleting=input.action==='transfer_delete';if(!deleting&&input.action!=='transfer_update')throw new Error('Unsupported Transfer correction.');
  if(!deleting&&input.from_account_id===input.to_account_id)throw new Error('Choose two different accounts.');
  const cents=value=>{if(typeof value!=='string'||!/^[-]?\d+\.\d{2}$/.test(value))throw new Error('Refresh exact account balances before correcting.');return BigInt(value.replace('.',''));};
  const amount=cents(local.transactionInputAmount(deleting?row.amount:input.amount)),old=cents(local.transactionInputAmount(row.amount));
  const format=value=>(value<0n?'-':'')+(value<0n?-value:value)/100n+'.'+String((value<0n?-value:value)%100n).padStart(2,'0');
  const ids=[...new Set([row.from_account_id,row.to_account_id,...(deleting?[]:[input.from_account_id,input.to_account_id])])].sort(),versions={};
  const balances=ids.map(id=>{const a=accounts.find(a=>a.id===id);if(!a||a.deleted_at!==null||a.currency!=='NPR'||!Number.isSafeInteger(a.version)||a.version<1||(!deleting&&[input.from_account_id,input.to_account_id].includes(id)&&!a.is_active))throw new Error('Refresh valid NPR accounts and their versions.');versions[id]=a.version;let after=cents(a.balance)+(id===row.from_account_id?old:0n)-(id===row.to_account_id?old:0n);if(!deleting)after=after-(id===input.from_account_id?amount:0n)+(id===input.to_account_id?amount:0n);if(after<0n)throw new Error('This correction would overdraw '+a.name+'. Funds already spent cannot be reversed.');return {id,name:a.name,before:a.balance,after:format(after),delta:format(after-cents(a.balance))};});
  return {account_versions:versions,balances};
 };
 local.transferInput=(input,accounts,categories)=>{
  if(input.from_account_id===input.to_account_id)throw new Error('Choose two different accounts.');
  const eligible=id=>accounts.find(a=>a.id===id&&a.is_active&&a.deleted_at===null&&a.currency==='NPR');
  const source=eligible(input.from_account_id),destination=eligible(input.to_account_id);
  if(!source||!destination)throw new Error('Choose two active NPR accounts.');
  const amount=local.transactionInputAmount(input.amount),fee=local.transactionInputAmount(input.fee,true);
  if(typeof source.balance!=='string'||!/^[-]?\d+\.\d{2}$/.test(source.balance))throw new Error('Refresh accounts before transferring.');
  if(BigInt(source.balance.replace('.',''))<BigInt(amount.replace('.',''))+BigInt(fee.replace('.','')))throw new Error('The source account has insufficient funds for the amount and fee.');
  const feeCategory=fee==='0.00'?null:input.fee_category_id;
  if(fee!=='0.00'&&!categories.some(c=>c.id===feeCategory&&c.category_type==='expense'&&c.status==='active'&&c.deleted_at===null))throw new Error('Choose an active expense category for the fee.');
  return {from_account_id:source.id,to_account_id:destination.id,amount,fee,fee_category_id:feeCategory};
 };
 const storageKey=()=> 'sanie-transaction-pending:'+window.SANIE_LOCAL_PROVIDER.id;
 const option=(id,label,selected)=>`<option value="${escape(id)}" ${id===selected?'selected':''}>${escape(label)}</option>`;
 local.transactionFilters=manager=>{
  if(!document.getElementById('tx-loading-skeleton')||!document.createElement)return;
  let controls=document.getElementById('canonical-transaction-filters');if(controls)return;
  controls=document.createElement('div');controls.id='canonical-transaction-filters';controls.className='row g-2 mb-3';
  controls.innerHTML='<div class="col-12 col-md-4"><label for="canonical-tx-search" class="form-label">Search</label><input id="canonical-tx-search" class="form-control" type="search" maxlength="500" placeholder="Description, account or category"></div>'+
   [['type','Type','<option value="">All types</option><option value="income">Income</option><option value="expense">Expense</option><option value="transfer">Transfer</option><option value="goal_contribution">Goal contribution</option>'],['account_id','Account','<option value="">All accounts</option>'+ (manager._supabaseTransactionOptions?.accounts||[]).map(r=>option(r.id,r.name,'')).join('')],['category_id','Category','<option value="">All categories</option>'+(manager._supabaseTransactionOptions?.categories||[]).map(r=>option(r.id,r.name,'')).join('')],['sort','Sort','<option value="date_desc">Newest first</option><option value="date_asc">Oldest first</option><option value="amount_desc">Largest amount</option><option value="amount_asc">Smallest amount</option>']].map(([id,label,options])=>`<div class="col-6 col-md-2"><label class="form-label" for="canonical-tx-${id}">${label}</label><select id="canonical-tx-${id}" class="form-select">${options}</select></div>`).join('')+
   '<div class="col-6 col-md-3"><label class="form-label" for="canonical-tx-start_date">From</label><input class="form-control" id="canonical-tx-start_date" type="date"></div><div class="col-6 col-md-3"><label class="form-label" for="canonical-tx-end_date">To</label><input class="form-control" id="canonical-tx-end_date" type="date"></div><div class="col-12 col-md-6 d-flex flex-wrap align-items-end gap-2"><button type="button" class="btn btn-secondary" id="canonical-tx-clear">Clear filters</button><button type="button" class="btn btn-secondary" id="canonical-tx-refresh">Refresh</button><button type="button" class="btn btn-secondary" id="canonical-tx-recover">Check pending change</button></div>';
  document.getElementById('tx-loading-skeleton').before(controls);
  let timer;for(const key of ['search','type','account_id','category_id','sort','start_date','end_date']){const el=document.getElementById('canonical-tx-'+key);el.value=manager.filters[key]|| (key==='sort'?'date_desc':'');const apply=()=>{manager.filters[key]=el.value;manager.loadTransactions(1);};el.addEventListener(key==='search'?'input':'change',()=>{if(key==='search'){clearTimeout(timer);timer=setTimeout(apply,200);}else apply();});}
  document.getElementById('canonical-tx-clear').onclick=()=>{clearTimeout(timer);manager.filters={};controls.remove();manager.loadTransactions(1);};document.getElementById('canonical-tx-refresh').onclick=()=>manager.loadTransactions(manager.currentPage);
  document.getElementById('canonical-tx-recover').onclick=()=>manager.recoverTransaction();
 };
 const submitting=new Set();
 local.transactionSend=async intent=>{
  if(!caps()[intent.action])throw new Error('Transaction writes are not activated.');
  const key=storageKey();if(submitting.has(key))throw new Error('A transaction is already being submitted. Wait for its result.');
  const saved=sessionStorage.getItem(key),json=JSON.stringify(intent);if(saved&&saved!==json)throw new Error('Resolve the pending transaction before starting another change.');
  sessionStorage.setItem(key,json);let response,result;
  submitting.add(key);try{
  try{response=await fetch('/sanie/backend/api/transactions/mutate',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json'},body:JSON.stringify({...intent,csrf:window.SANIE_LOCAL_PROVIDER.csrf})});result=await response.json();}catch{throw new Error('Outcome unknown. Check pending change before doing anything else.');}
  if(!response.ok||result.success!==true||result.data?.id!==intent.id||!Number.isInteger(result.data.version)||typeof result.data.deleted!=='boolean'||typeof result.data.replayed!=='boolean'){
   if(!response.ok&&response.status<500&&!saved&&['VALIDATION_ERROR','CONFLICT','NOT_FOUND','FORBIDDEN_REFERENCE','DATA_GENERATION_MISMATCH','IDEMPOTENCY_MISMATCH','INVALID_STATE','INSUFFICIENT_FUNDS','UNAUTHENTICATED'].includes(result.code))sessionStorage.removeItem(key);
   const error=new Error(result.code==='INSUFFICIENT_FUNDS'?'The account has insufficient funds.':result.code==='CONFLICT'?'This transaction changed. Refresh and review it.':result.code==='FORBIDDEN_REFERENCE'?'Choose valid accounts and categories.':'Change not confirmed. Check pending change before trying again.');error.status=response.status;throw error;
  }
  sessionStorage.removeItem(key);local.financialDataChanged?.();return result;
  }finally{submitting.delete(key);}
 };
 document.addEventListener('DOMContentLoaded',()=>{
  const proto=TransactionsManager.prototype;
  proto._openForm=async function(id,initialType='expense'){
   if(!id&&!caps().create&&!caps().transfer)return NotificationService.info('Transaction writes are unavailable pending hosted verification.');
   const o=this._supabaseTransactionOptions;if(!o)return NotificationService.error('Refresh transactions before making a change.');
   const row=id?this.transactions.find(r=>r.id===id):null;if(row?.type==='transfer')return this._openTransferCorrection(id,'transfer_update');if(id&&(!caps().update||!row?.ordinary_editable))return NotificationService.error('This transaction cannot be edited here.');
   if(!id&&!caps().create&&!caps().transfer)return NotificationService.info('Transaction writes are pending hosted verification.');
   if(sessionStorage.getItem(storageKey()))return this.recoverTransaction();
   const accounts=o.accounts.filter(r=>(r.is_active||(row?.type==='income'&&r.id===row.account_id))&&r.deleted_at===null&&r.currency==='NPR'),cats=o.categories.filter(r=>r.status==='active'&&r.deleted_at===null),subs=o.subcategories.filter(r=>r.status==='active'&&r.deleted_at===null);
   const field=(key,label,type,value)=>`<div class="col-sm-6"><label class="form-label" for="canonical-transaction-${key}">${label}</label><input class="form-control" id="canonical-transaction-${key}" name="${key}" type="${type}" value="${escape(value)}" ${key==='amount'||key==='fee'?'inputmode="decimal"':''} ${key==='description'?'maxlength="255"':''}></div>`;
   const select=(key,label,options)=>`<div class="col-sm-6"><label class="form-label" for="canonical-transaction-${key}">${label}</label><select class="form-select" id="canonical-transaction-${key}" name="${key}">${options}</select></div>`;
   const today=DateUtils.getKathmanduDateString(),methods=[...new Set(['cash','bank_transfer','card','mobile_payment','other',...(row?.payment_method?[row.payment_method]:[])])];let intent=null,busy=false;
   const body='<form id="canonical-transaction-form"><div class="row g-3">'+select('type','Type',row?option(row.type,row.type,row.type):[['income','Income'],['expense','Expense'],['transfer','Transfer']].filter(([t])=>caps()[t==='transfer'?'transfer':'create']).map(([t,l])=>option(t,l,initialType)).join(''))+
    field('amount','Amount (Rs)','text',row?.amount||'')+field('date','Date','date',row?.date||today)+field('description','Description','text',row?.description||'')+
    '<div id="canonical-ordinary-fields" class="row g-3 m-0">'+select('account_id','Account',accounts.map(r=>option(r.id,r.name,row?.account_id)).join(''))+select('category_id','Category','')+select('subcategory_id','Subcategory','')+select('payment_method','Payment method',methods.map(v=>option(v,v.replaceAll('_',' '),row?.payment_method||'cash')).join(''))+'</div>'+
    '<div id="canonical-transfer-fields" class="row g-3 m-0">'+select('from_account_id','From account',accounts.map(r=>option(r.id,r.name,'')).join(''))+select('to_account_id','To account',accounts.map(r=>option(r.id,r.name,'')).join(''))+field('fee','Transfer fee (Rs)','text','0.00')+select('fee_category_id','Fee category',option('','No fee','')+cats.filter(r=>r.category_type==='expense').map(r=>option(r.id,r.name,'')).join(''))+'<p class="form-text mb-0" role="status" id="canonical-transfer-balance"></p></div></div><p class="text-danger mt-3" role="alert" id="canonical-transaction-error"></p></form>';
   window.modalService.open({title:row?'Edit transaction':'New transaction',bodyHTML:body,saveText:'Save transaction',onSave:async()=>{
    if(busy)return;const form=document.getElementById('canonical-transaction-form');
    try{
     if(!intent){const value=key=>form.elements.namedItem(key).value,type=value('type'),amount=local.transactionInputAmount(value('amount'));
      const action=row?'update':type==='transfer'?'transfer':'create';intent={action,id:row?.id||crypto.randomUUID(),request_id:crypto.randomUUID(),data_generation:o.data_generation,amount,date:value('date'),description:value('description')};
      if(row)intent.expected_version=row.version;
      if(action==='transfer')Object.assign(intent,local.transferInput({from_account_id:value('from_account_id'),to_account_id:value('to_account_id'),amount,fee:value('fee'),fee_category_id:value('fee_category_id')||null},accounts,cats));
      else Object.assign(intent,{type,account_id:value('account_id'),category_id:value('category_id'),subcategory_id:value('subcategory_id')||null,payment_method:row?row.payment_method:value('payment_method')});
     }
     busy=true;await local.transactionSend(intent);window.modalService.close();await this.loadTransactions(this.currentPage);NotificationService.success('Transaction saved. Account balances and Budget spending refresh from the ledger.');
    }catch(e){document.getElementById('canonical-transaction-error').textContent=e.message;if(!sessionStorage.getItem(storageKey()))intent=null;else form.querySelectorAll('input,select').forEach(el=>el.disabled=true);}finally{busy=false;}
   }});
   const form=document.getElementById('canonical-transaction-form'),type=document.getElementById('canonical-transaction-type'),category=document.getElementById('canonical-transaction-category_id'),sub=document.getElementById('canonical-transaction-subcategory_id');
   const source=document.getElementById('canonical-transaction-from_account_id'),destination=document.getElementById('canonical-transaction-to_account_id'),feeInput=document.getElementById('canonical-transaction-fee'),feeCategory=document.getElementById('canonical-transaction-fee_category_id');
   const other=accounts.find(a=>a.id!==source.value);if(other)destination.value=other.id;
   const transferFeedback=()=>{const account=accounts.find(a=>a.id===source.value),hint=document.getElementById('canonical-transfer-balance');let hasFee=true;try{hasFee=local.transactionInputAmount(feeInput.value,true)!=='0.00';}catch{}feeCategory.disabled=!hasFee;if(!hasFee)feeCategory.value='';hint.textContent=source.value===destination.value?'Choose two different accounts.':account?'Source balance: '+(account.balance.startsWith('-')?'− ':'')+'Rs '+local.transactionAmount(account.balance.replace(/^-/,''))+'. Amount and fee are deducted together; balances are checked again when saving.':'Choose a source account.';};
   source.onchange=transferFeedback;destination.onchange=transferFeedback;feeInput.oninput=transferFeedback;transferFeedback();
   const updateSubs=()=>{const eligible=subs.filter(r=>r.category_id===category.value),missing=row?.subcategory_id&&category.value===row.category_id&&!eligible.some(r=>r.id===row.subcategory_id);sub.innerHTML=option('','None','')+(missing?option(row.subcategory_id,'Current subcategory unavailable — choose another',row.subcategory_id):'')+eligible.map(r=>option(r.id,r.name,row?.subcategory_id)).join('');};
   const updateType=()=>{const transfer=type.value==='transfer';document.getElementById('canonical-ordinary-fields').hidden=transfer;document.getElementById('canonical-transfer-fields').hidden=!transfer;const eligible=cats.filter(r=>r.category_type===type.value);category.innerHTML=(row&&!eligible.some(r=>r.id===row.category_id)?option('','Choose an active category',''):'')+eligible.map(r=>option(r.id,r.name,row?.category_id)).join('');updateSubs();};type.onchange=updateType;category.onchange=updateSubs;updateType();
   if(row&&!accounts.some(r=>r.id===row.account_id)){const account=document.getElementById('canonical-transaction-account_id');account.insertAdjacentHTML('afterbegin',option('','Choose an active account',''));account.value='';}
   if(row){type.disabled=true;const payment=document.getElementById('canonical-transaction-payment_method');if(row.payment_method===null){payment.insertAdjacentHTML('afterbegin',option('','Not specified',''));payment.value='';}payment.disabled=true;}
   form.onsubmit=e=>e.preventDefault();for(const key of ['modal-draft-btn','modal-reset-btn']){const el=document.getElementById(key);if(el)el.style.display='none';}
  };
  proto.editTransaction=function(id){return this._openForm(id);};
  proto._openTransferCorrection=function(id,action){
   const row=this.transactions.find(r=>r.id===id),o=this._supabaseTransactionOptions;if(!o?.transfer_correction_capabilities?.[action]||row?.transfer_correctable!==true)return NotificationService.info('Transfer corrections await verified backend and hosted acceptance.');
   if(sessionStorage.getItem(storageKey()))return this.recoverTransaction();
   const deleting=action==='transfer_delete',accounts=o.accounts,eligible=accounts.filter(a=>a.is_active&&a.deleted_at===null&&a.currency==='NPR');let busy=false,intent=null;
   const select=(key,label,value)=>`<label class="form-label" for="correction-${key}">${label}</label><select class="form-select mb-3" id="correction-${key}">${eligible.map(a=>option(a.id,a.name,value)).join('')}</select>`;
   const fields=deleting?'<p>The Transfer will be soft-deleted and both account balances corrected atomically. Its record and request receipt are retained. Already-spent destination funds may block deletion.</p>':select('from','From account',row.from_account_id)+select('to','To account',row.to_account_id)+`<label for="correction-amount" class="form-label">Amount (Rs)</label><input id="correction-amount" class="form-control mb-3" inputmode="decimal" value="${escape(row.amount)}"><label for="correction-date" class="form-label">Date</label><input id="correction-date" class="form-control mb-3" type="date" value="${escape(row.date)}"><label for="correction-description" class="form-label">Description</label><input id="correction-description" class="form-control mb-3" maxlength="255" value="${escape(row.description)}">`;
   const read=()=>({action,...(deleting?{}:{from_account_id:document.getElementById('correction-from').value,to_account_id:document.getElementById('correction-to').value,amount:local.transactionInputAmount(document.getElementById('correction-amount').value),date:document.getElementById('correction-date').value,description:document.getElementById('correction-description').value})});
   const preview=()=>{const area=document.getElementById('correction-preview'),error=document.getElementById('canonical-transaction-error');try{const result=local.transferCorrectionPreview(row,read(),accounts);area.innerHTML='<ul class="list-unstyled mb-0">'+result.balances.map(a=>`<li>${escape(a.name)}: Rs ${escape(a.before)} → Rs ${escape(a.after)}</li>`).join('')+'</ul>';error.textContent='';document.getElementById('modal-save-btn').disabled=busy;return result;}catch(e){error.textContent=e.message;area.textContent='Refresh and review this correction.';document.getElementById('modal-save-btn').disabled=true;return null;}};
   window.modalService.open({title:deleting?'Delete Transfer':'Edit Transfer',bodyHTML:fields+'<p class="small text-muted">Zero-fee Transfers only. All touched account versions are checked when saving.</p><div id="correction-preview" role="status"></div><p id="canonical-transaction-error" role="alert" class="text-danger mt-3"></p>',saveText:deleting?'Soft-delete Transfer':'Save Transfer',onSave:async()=>{if(busy)return;const projected=preview();if(!projected)return;intent??={...read(),id,request_id:crypto.randomUUID(),data_generation:o.data_generation,expected_version:row.version,account_versions:projected.account_versions};busy=true;document.getElementById('modal-save-btn').disabled=true;try{await local.transactionSend(intent);window.modalService.close();await this.loadTransactions(this.currentPage);NotificationService.success('Transfer correction confirmed.');}catch(e){document.getElementById('canonical-transaction-error').textContent=e.message;}finally{busy=false;const save=document.getElementById('modal-save-btn');if(save)save.disabled=!!sessionStorage.getItem(storageKey());}}});
   for(const key of ['from','to','amount','date','description']){const el=document.getElementById('correction-'+key);if(el){el.oninput=preview;el.onchange=preview;}}preview();
  };
  proto.deleteTransaction=function(id){const row=this.transactions.find(r=>r.id===id);if(row?.type==='transfer')return this._openTransferCorrection(id,'transfer_delete');if(!caps().delete||!row?.ordinary_editable)return NotificationService.info('Deletion is unavailable for this transaction.');
   if(sessionStorage.getItem(storageKey()))return this.recoverTransaction();let busy=false;const intent={action:'delete',id,expected_version:row.version,request_id:crypto.randomUUID(),data_generation:this._supabaseTransactionOptions.data_generation};
   window.modalService.open({title:'Delete transaction',bodyHTML:'<p>This marks the transaction deleted and reverses its account and Budget effects through the canonical ledger. The record is retained.</p><p role="alert" id="canonical-transaction-error"></p>',saveText:'Delete transaction',onSave:async()=>{if(busy)return;busy=true;try{await local.transactionSend(intent);window.modalService.close();await this.loadTransactions(this.currentPage);NotificationService.success('Transaction deleted.');}catch(e){document.getElementById('canonical-transaction-error').textContent=e.message;}finally{busy=false;}}});
  };
  proto.recoverTransaction=async function(){
   try{const result=await local.request('/transactions/recovery');if(!result.success)throw new Error('Recovery unavailable.');const state=result.data;
    if(!state.pending){sessionStorage.removeItem(storageKey());if(state.confirmation)local.financialDataChanged?.();await this.loadTransactions(this.currentPage);return NotificationService.info(state.confirmation?'Saved change confirmed from the ledger.':'No pending transaction change.');}
    sessionStorage.setItem(storageKey(),JSON.stringify(state.input));let busy=false;
    window.modalService.open({title:'Pending transaction change',bodyHTML:'<p>The outcome is unresolved. Keep this request unchanged.</p>'+(!state.manual_replay_supported?'<p>Edit and deletion recovery is read-only because these RPCs have no request receipt. Review the ledger before any further action.</p>':'<p>You may explicitly replay the identical create request using its original request UUID.</p>')+'<p role="alert" id="canonical-transaction-error"></p>',saveText:state.manual_replay_supported?'Replay saved request':'Check ledger again',onSave:async()=>{if(busy)return;busy=true;try{if(!state.manual_replay_supported){window.modalService.close();return this.recoverTransaction();}await local.transactionSend(state.input);window.modalService.close();await this.loadTransactions(this.currentPage);}catch(e){document.getElementById('canonical-transaction-error').textContent=e.message;}finally{busy=false;}}});
   }catch(e){NotificationService.error(e.message);}
  };
 });
})();
