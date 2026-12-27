// Node VM only: exercises the real provider and submit adapter without a browser.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const listeners={},events=[],store=new Map(),reads=[];
class APIError extends Error {constructor(message,options){super(message);Object.assign(this,options);}}
class TransactionsManager {}
const context={APIError,TransactionsManager,structuredClone,URLSearchParams,AbortController,DOMException,BigInt,
 location:{hostname:'localhost'},CustomEvent:class {constructor(type,options){this.type=type;this.detail=options.detail;}},
 window:{SANIE_LOCAL_PROVIDER:{id:'owner',csrf:'csrf',transaction_capabilities:{create:true}},addEventListener(){}},
 document:{getElementById:()=>null,querySelectorAll:()=>[],addEventListener(type,fn){(listeners[type]??=[]).push(fn);},dispatchEvent(event){events.push(event);}},
 sessionStorage:{getItem:k=>store.get(k)||null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},
 fetch:(url,options)=>new Promise(resolve=>reads.push({url,options,resolve}))};
vm.createContext(context);
for(const file of ['website-provider.js','website-transactions.js'])vm.runInContext(fs.readFileSync('web/supabase-pilot/assets/'+file,'utf8'),context);
const local=context.window.SanIELocalWebsite;
(async()=>{
 const recovery=local.request('/transactions/recovery');
 assert.equal(reads[0].url,'/sanie/backend/api/transactions/recovery');
 assert.equal(reads[0].options.cache,'no-store');
 reads.shift().resolve({ok:true,json:async()=>({success:true,data:{pending:false}})});await recovery;
 // The mutation must invalidate in-flight reads before consumers refresh.
 const old=local.request('/accounts/overview');
 const intent={action:'create',id:'income-id',request_id:'stable-request',type:'income'};
 const save=local.transactionSend(intent);
 assert.equal(events.length,0);
 const submit=reads.pop();assert.equal(submit.options.method,'POST');assert.equal(JSON.parse(submit.options.body).csrf,'csrf');
 let aborted=false;
 const dashboard=context.window.dashboardManager={_isLoading:true,_supabaseDashboardEpoch:3,_supabaseDashboardController:{abort(){aborted=true;}}};
 submit.resolve({ok:true,json:async()=>({success:true,data:{id:intent.id,version:1,deleted:false,replayed:false}})});
 await save;assert.equal(events.length,1);assert.equal(events[0].type,'app:data-changed');assert.equal(store.size,0);
 assert(aborted);assert.equal(dashboard._isLoading,false);assert.equal(dashboard._supabaseDashboardEpoch,4);
 const fresh=local.request('/accounts/overview');assert.equal(reads.length,2,'refresh must not share a pre-commit read');
 reads[0].resolve({ok:true,json:async()=>({data:{balance:'100.00'}})});await old;
 const joined=local.request('/accounts/overview');assert.equal(reads.length,2,'old completion must not evict the new request');
 reads[1].resolve({ok:true,json:async()=>({data:{balance:'125.00'}})});
 assert.equal((await fresh).data.balance,'125.00');await joined;
 reads.length=0;
 const failed=local.transactionSend({...intent,id:'expense-id',type:'expense'});
 reads.pop().resolve({ok:false,status:409,json:async()=>({code:'INSUFFICIENT_FUNDS'})});
 await assert.rejects(failed,/insufficient funds/);assert.equal(events.length,1);assert.equal(store.size,0);
 const lost=local.transactionSend(intent);reads.pop().resolve({ok:true,json:async()=>({success:true,data:{id:'wrong-id'}})});
 await assert.rejects(lost,/not confirmed/);assert.equal(events.length,1);assert.equal(store.size,1);
 console.log('PASS recovery route, confirmed-only refresh events, stale read invalidation, dashboard cancellation, insufficient funds and uncertain outcomes');
})().catch(error=>{console.error(error);process.exitCode=1;});
