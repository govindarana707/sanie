// Runs actual menu and canonical form code in a Node VM, optionally fetched from localhost.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),crypto=require('node:crypto');
(async()=>{
 let appSource=fs.readFileSync('frontend/assets/js/app.js','utf8'),txSource=fs.readFileSync('web/supabase-pilot/assets/website-transactions.js','utf8');
 let capabilities={create:true,transfer:true,update:false,delete:false};
 if(process.argv.includes('--localhost')){
  for(const path of ['/sanie/frontend/','/sanie/frontend/index.html']){
   const response=await fetch('http://localhost'+path,{cache:'no-store'});assert.equal(response.status,200);
   const html=await response.text(),bootstrap=JSON.parse(html.match(/window\.SANIE_LOCAL_PROVIDER=(.*?);<\/script>/)[1]);
   assert.equal(bootstrap.transaction_capabilities.transfer,true);assert.equal(bootstrap.transaction_capabilities.create,true);
   assert.equal(bootstrap.transaction_capabilities.update,false);assert.equal(bootstrap.transaction_capabilities.delete,false);
   capabilities=bootstrap.transaction_capabilities;
   const appURL=html.match(/src="(assets\/js\/app\.js\?v=[a-f0-9]{64})"/);assert(appURL,'Quick Add script must be content-versioned');
   appSource=await (await fetch(new URL(appURL[1],'http://localhost'+path))).text();
   assert.equal(appURL[1].split('=')[1],crypto.createHash('sha256').update(fs.readFileSync('frontend/assets/js/app.js')).digest('hex'));
   const txURL=html.match(/src="([^" ]*website-transactions\.js\?v=[a-f0-9]{64})"/);assert(txURL);
   txSource=await (await fetch(new URL(txURL[1],'http://localhost'))).text();
  }
 }
 const elements=new Map(),callbacks=[],store=new Map();let modal,submitted,navigations=0,refreshes=0;
 function element(id){if(!elements.has(id))elements.set(id,{id,value:'',style:{},dataset:{},disabled:false,hidden:false,events:{},setAttribute(){},addEventListener(type,fn){this.events[type]=fn;},focus(){},contains(){return false;},querySelectorAll(){return [];},querySelector(){return null;}});return elements.get(id);}
 const document={getElementById:element,querySelectorAll:()=>[],addEventListener(type,fn){if(type==='DOMContentLoaded')callbacks.push(fn);},body:{appendChild(){}},createElement(){
  const menu=element('quick-add-menu');
  Object.defineProperty(menu,'innerHTML',{configurable:true,set(html){this.buttons=[...html.matchAll(/<button[^>]*data-quick-add-action="([^"]+)"([^>]*)>(.*?)<\/button>/gs)].map(m=>({dataset:{quickAddAction:m[1]},disabled:/\bdisabled\b/.test(m[2]),locked:/quick-add-lock/.test(m[3]),events:{},addEventListener(type,fn){this.events[type]=fn;}}));}});
  menu.querySelectorAll=()=>menu.buttons||[];return menu;
 }};
 class TransactionsManager{_renderMobileCards(){} onUnmount(){}}
 const local={financialDataChanged(){refreshes++;}},window={SanIELocalWebsite:local,SANIE_LOCAL_PROVIDER:{id:'synthetic-owner',csrf:'synthetic',transaction_capabilities:capabilities,tasks_writes_enabled:false,budget_writes_enabled:false},setTimeout(){}};
 window.modalService={open(options){modal=options;
  for(const m of options.bodyHTML.matchAll(/<select[^>]*id="([^"]+)"[^>]*>(.*?)<\/select>/gs)){
   const choices=[...m[2].matchAll(/<option value="([^"]*)"([^>]*)>/g)];element(m[1]).value=(choices.find(c=>/selected/.test(c[2]))||choices[0])?.[1]||'';
  }
  for(const m of options.bodyHTML.matchAll(/<input[^>]*id="([^"]+)"[^>]*value="([^"]*)"/g))element(m[1]).value=m[2];
  element('canonical-transaction-form').elements={namedItem:key=>element('canonical-transaction-'+key)};
 },close(){}};
 const context={window,document,TransactionsManager,BigInt,crypto,DateUtils:{getKathmanduDateString:()=> '2026-12-27'},NotificationService:{info:message=>{throw Error(message);},error:message=>{throw Error(message);},success(){}},sessionStorage:{getItem:k=>store.get(k)||null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},fetch:async(_url,options)=>{submitted=JSON.parse(options.body);return {ok:true,json:async()=>({success:true,data:{id:submitted.id,version:1,deleted:false,replayed:false}})};}};
 vm.createContext(context);vm.runInContext(txSource,context);callbacks.forEach(fn=>fn());
 const start=appSource.indexOf('    setupQuickAdd() {'),end=appSource.indexOf('    setupProfileButton()',start);assert(start>=0&&end>start);
 vm.runInContext('class QuickAddHarness {\n'+appSource.slice(start,end)+'\n};new QuickAddHarness().setupQuickAdd();',context);
 const manager=window.transactionsManager=new TransactionsManager();manager.transactions=[];manager.currentPage=1;
 manager.loadTransactions=async()=>{manager._supabaseTransactionOptions={data_generation:1,accounts:[{id:'source',name:'Source',is_active:true,currency:'NPR',deleted_at:null,balance:'100.00'},{id:'destination',name:'Destination',is_active:true,currency:'NPR',deleted_at:null,balance:'20.00'}],categories:[],subcategories:[]};};
 window.appRouter={navigate:async page=>{assert.equal(page,'transactions');navigations++;}};
 const openMenu=()=>{element('quick-add-btn').events.click();return element('quick-add-menu').buttons;};
 let buttons=openMenu();for(const name of ['income','expense','transfer']){const b=buttons.find(b=>b.dataset.quickAddAction===name);assert.equal(b.disabled,false);assert.equal(b.locked,false);}
 for(const name of ['task','budget','savings'])assert.equal(buttons.find(b=>b.dataset.quickAddAction===name).disabled,true);
 await buttons.find(b=>b.dataset.quickAddAction==='transfer').events.click();
 assert.equal(navigations,1);assert.equal(element('canonical-transaction-type').value,'transfer');
 assert.equal(element('canonical-transfer-fields').hidden,false);assert.equal(element('canonical-ordinary-fields').hidden,true);
 element('canonical-transaction-amount').value='25.01';await modal.onSave();
 assert.equal(submitted.action,'transfer');assert.equal(submitted.from_account_id,'source');assert.equal(submitted.to_account_id,'destination');assert.equal(submitted.amount,'25.01');assert.equal(refreshes,1);
 for(const name of ['income','expense']){buttons=openMenu();await buttons.find(b=>b.dataset.quickAddAction===name).events.click();assert.equal(element('canonical-transaction-type').value,name);assert.equal(element('canonical-ordinary-fields').hidden,false);}
 window.SANIE_LOCAL_PROVIDER.transaction_capabilities.transfer=false;
 buttons=openMenu();const locked=buttons.find(b=>b.dataset.quickAddAction==='transfer');assert.equal(locked.disabled,true);assert.equal(locked.locked,true);
 const before=navigations;await locked.events.click();assert.equal(navigations,before);
 console.log('PASS '+(process.argv.includes('--localhost')?'localhost HTML/bootstrap/versioned assets + ':'')+'Quick Add unlocked transfer → canonical transfer form → transfer submission/refresh; income/expense preserved; unrelated and disabled actions remain locked');
})().catch(error=>{console.error(error);process.exitCode=1;});
