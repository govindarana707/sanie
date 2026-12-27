// Actual Quick Add and canonical budget forms in a Node VM; no browser/hosted writes.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),crypto=require('node:crypto');
(async()=>{
 let app=fs.readFileSync('frontend/assets/js/app.js','utf8'),budgets=fs.readFileSync('web/supabase-pilot/assets/website-budgets.js','utf8');
 if(process.argv.includes('--localhost')){
  for(const path of ['/sanie/frontend/','/sanie/frontend/index.html']){
   const response=await fetch('http://localhost'+path,{cache:'no-store'});assert.equal(response.status,200);const html=await response.text();
   const bootstrap=JSON.parse(html.match(/window\.SANIE_LOCAL_PROVIDER=(.*?);<\/script>/)[1]);assert.equal(bootstrap.budget_writes_enabled,true);
   for(const [file,assign] of [['app',text=>app=text],['website-budgets',text=>budgets=text]]){
    const url=html.match(new RegExp('src="([^" ]*'+file+'\\.js\\?v=[a-f0-9]{64})"'));assert(url);assign(await(await fetch(new URL(url[1],'http://localhost'+path))).text());
   }
  }
 }
 const elements=new Map(),callbacks=[],store=new Map(),requests=[];let modal,refreshes=0,loads=0;
 class Element{
  constructor(){this.value='';this.style={};this.dataset={};this.children=[];this.events={};this.disabled=false;this.hidden=false;this.classList={toggle(){},add(){},remove(){}};}
  setAttribute(){} removeAttribute(){} focus(){} contains(){return false;} prepend(){} before(){} after(){} remove(){}
  appendChild(child){this.children.push(child);} replaceChildren(...children){this.children=children;} get options(){return this.children;}
  addEventListener(type,fn){this.events[type]=fn;} querySelector(){return null;} querySelectorAll(){return this.buttons||[];} reportValidity(){return true;}
  set innerHTML(html){this.html=html;this.buttons=[...html.matchAll(/<button[^>]*data-quick-add-action="([^"]+)"([^>]*)>(.*?)<\/button>/gs)].map(m=>Object.assign(new Element(),{dataset:{quickAddAction:m[1]},disabled:/\bdisabled\b/.test(m[2]),locked:/quick-add-lock/.test(m[3])}));}
 }
 const el=id=>{if(!elements.has(id))elements.set(id,new Element());return elements.get(id);};
 const document={getElementById:el,querySelector:()=>null,querySelectorAll:()=>[],createElement:()=>new Element(),body:{appendChild(menu){elements.set('quick-add-menu',menu);}},addEventListener(type,fn){if(type==='DOMContentLoaded')callbacks.push(fn);}};
 class BudgetsManager{onMount(){} onUnmount(){} async renderBudgets(){} _selectedMonthRange(){return {endDate:'2026-12-31'};}}
 const local={financialDataChanged(){refreshes++;},request:async path=>{assert.equal(path,'/categories?type=expense');return {success:true,data:[{id:'category',name:'Food',category_type:'expense',status:'active'}]};}};
 const window={SanIELocalWebsite:local,SANIE_LOCAL_PROVIDER:{id:'synthetic-owner',csrf:'csrf',budget_writes_enabled:true,transaction_capabilities:{},tasks_writes_enabled:false},setTimeout(){}};
 window.modalService={open(options){modal=options;
  for(const m of options.bodyHTML.matchAll(/<input[^>]*id="([^"]+)"[^>]*value="([^"]*)"/g))el(m[1]).value=m[2];
  for(const m of options.bodyHTML.matchAll(/<select[^>]*id="([^"]+)"[^>]*>(.*?)<\/select>/gs)){
   const choices=[...m[2].matchAll(/<option([^>]*)>(.*?)<\/option>/g)],choice=choices.find(c=>/selected/.test(c[1]))||choices[0];
   el(m[1]).value=choice?.[1].match(/value="([^"]*)"/)?.[1]??choice?.[2]??'';el(m[1]).children=[];
  }
 },close(){}};
 const context={window,document,BudgetsManager,crypto,Formatters:{escapeHTML:String},Option:class extends Element{constructor(text,value){super();this.textContent=text;this.value=value;}},categoriesAPI:{getSubcategories:async()=>({success:true,data:[{id:'subcategory',name:'Meals',status:'active'}]})},NotificationService:{info(){},success(){},error:message=>{throw Error(message);}},sessionStorage:{getItem:k=>store.get(k)||null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},fetch:async(url,options)=>{assert.equal(url,'/sanie/backend/api/budgets/mutate');const input=JSON.parse(options.body);requests.push(input);return {ok:true,json:async()=>({success:true,data:{id:input.id,version:2,replayed:false}})};}};
 vm.createContext(context);vm.runInContext(budgets,context);callbacks.forEach(fn=>fn());
 const manager=window.budgetsManager=new BudgetsManager();manager.budgets=[];manager.selectedMonth='2026-12';manager._supabaseBudgetData={data_generation:1,catalog:[]};manager.loadBudgets=async()=>{loads++;};
 window.appRouter={navigate:async page=>assert.equal(page,'budgets')};
 const a=app.indexOf('    setupQuickAdd() {'),b=app.indexOf('    setupProfileButton()',a);vm.runInContext('class QuickAdd { '+app.slice(a,b)+' };new QuickAdd().setupQuickAdd();',context);
 el('quick-add-btn').events.click();let button=el('quick-add-menu').buttons.find(b=>b.dataset.quickAddAction==='budget');assert.equal(button.disabled,false);assert.equal(button.locked,false);
 await button.events.click();assert.equal(modal.title,'Create budget');
 el('canonical-budget-name').value='Meals';el('canonical-budget-amount').value='100.25';el('canonical-budget-period').value='weekly';el('canonical-budget-category').value='category';await el('canonical-budget-category').onchange();el('canonical-budget-subcategory').value='subcategory';
 await modal.onSave();assert.equal(requests[0].action,'create');assert.equal(requests[0].period,'weekly');assert.equal(requests[0].amount,'100.25');assert.equal(requests[0].category_id,'category');assert.equal(requests[0].subcategory_id,'subcategory');assert.equal(refreshes,1);assert.equal(loads,1);
 // Catalog entries outside the selected month must update/archive, never become a new allocation.
 manager._supabaseBudgetData.catalog=[{id:'outside-month',name:'Older allocation',amount:'80.00',period:'monthly',start_date:'2026-11-01',end_date:'2026-11-30',alert_threshold:80,category_id:null,subcategory_id:null,version:3}];
 await manager.showBudgetForm('outside-month');assert.equal(modal.title,'Edit budget');await modal.onSave();assert.equal(requests[1].action,'update');assert.equal(requests[1].id,'outside-month');assert.equal(requests[1].expected_version,3);
 await manager.deleteBudget('outside-month');assert.equal(modal.title,'Archive budget');await modal.onSave();assert.equal(requests[2].action,'archive');assert.equal(refreshes,3);
 let release;context.fetch=()=>new Promise(resolve=>{release=resolve;});const intent={action:'create',id:'pending',request_id:'stable-request'};
 const pending=manager.submitBudgetIntent(intent);await assert.rejects(manager.submitBudgetIntent(intent),/already being submitted/);
 release({ok:true,json:async()=>({success:true,data:{id:'pending',version:1,replayed:false}})});await pending;assert.equal(store.size,0);
 window.SANIE_LOCAL_PROVIDER.budget_writes_enabled=false;el('quick-add-btn').events.click();el('quick-add-btn').events.click();button=el('quick-add-menu').buttons.find(b=>b.dataset.quickAddAction==='budget');assert.equal(button.disabled,true);assert.equal(button.locked,true);
 console.log('PASS '+(process.argv.includes('--localhost')?'localhost bootstrap/assets + ':'')+'Quick Add budget form, category/subcategory/period payload, create/edit/archive, outside-month catalog actions, refresh and concurrent duplicate protection');
})().catch(error=>{console.error(error);process.exitCode=1;});
