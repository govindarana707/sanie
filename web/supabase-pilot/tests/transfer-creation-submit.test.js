// Real submission adapter, synthetic responses only; no browser or network.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const store=new Map();let refreshes=0,calls=0,release;
const local={financialDataChanged(){refreshes++;}};
const context={window:{SanIELocalWebsite:local,SANIE_LOCAL_PROVIDER:{id:'owner',csrf:'csrf',transaction_capabilities:{transfer:true}}},
 TransactionsManager:class{},BigInt,sessionStorage:{getItem:k=>store.get(k)||null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},
 document:{getElementById:()=>null,querySelectorAll:()=>[],addEventListener(){}},
 fetch:(url,options)=>{calls++;assert.equal(url,'/sanie/backend/api/transactions/mutate');assert.equal(JSON.parse(options.body).csrf,'csrf');return new Promise(resolve=>{release=resolve;});}};
vm.createContext(context);vm.runInContext(fs.readFileSync('web/supabase-pilot/assets/website-transactions.js','utf8'),context);
(async()=>{
 const intent={action:'transfer',id:'transfer-id',request_id:'original-request',from_account_id:'source',to_account_id:'destination',amount:'25.01',fee:'0.00'};
 const first=local.transactionSend(intent);
 await assert.rejects(local.transactionSend(intent),/already being submitted/);assert.equal(calls,1);
 release({ok:true,json:async()=>({success:true,data:{id:intent.id,version:1,deleted:false,replayed:false}})});
 await first;assert.equal(refreshes,1);assert.equal(store.size,0);
 const insufficient=local.transactionSend({...intent,id:'insufficient'});
 release({ok:false,status:409,json:async()=>({code:'INSUFFICIENT_FUNDS'})});
 await assert.rejects(insufficient,/insufficient funds/);assert.equal(refreshes,1);assert.equal(store.size,0);
 // Lost outcome retains the original transfer and permits only identical replay.
 context.fetch=async()=>{throw Error('Lost reply');};
 await assert.rejects(local.transactionSend(intent),/Outcome unknown/);assert.equal(store.size,1);
 await assert.rejects(local.transactionSend({...intent,request_id:'different'}),/pending transaction/);
 context.fetch=async(_url,options)=>{assert.equal(JSON.parse(options.body).request_id,intent.request_id);return {ok:true,json:async()=>({success:true,data:{id:intent.id,version:1,deleted:false,replayed:true}})};};
 await local.transactionSend(intent);assert.equal(store.size,0);assert.equal(refreshes,2);
 console.log('PASS transfer submission, duplicate click prevention, insufficient funds, unchanged recovery/replay and confirmed refresh');
})().catch(error=>{console.error(error);process.exitCode=1;});
