const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync('frontend/assets/js/dashboard.js','utf8');
const method=source.slice(source.indexOf('    setDashboardGreeting() {'),source.indexOf('    initCharts()',source.indexOf('    setDashboardGreeting() {')));
const elements=new Map();let hour=14,created=0;
const element=id=>{if(!elements.has(id))elements.set(id,{textContent:'',style:{},disabled:false,hidden:false,setAttribute(){},remove(){elements.delete(id);},prepend(){},replaceChildren(){},querySelector:()=>({textContent:''})});return elements.get(id);};
const window={SANIE_LOCAL_PROVIDER:{id:'owner',first_name:'Mira',last_name:'Shrestha',full_name:'Mira Shrestha'},addEventListener(){}};
const context={window,Date:class {getHours(){return hour;}},AbortController,document:{getElementById:id=>id==='dashboard-provider-status'?(elements.get(id)||null):element(id),querySelectorAll:()=>[],createElement(){created++;return element('dashboard-provider-status');},addEventListener(){}},location:{hostname:'localhost'}};
vm.createContext(context);vm.runInContext('class Greeting { '+method+' };globalThis.greet=()=>new Greeting().setDashboardGreeting();',context);
for(const [h,expected] of [[8,'Good Morning, Mira ☀️'],[14,'Good Afternoon, Mira 👋'],[20,'Good Evening, Mira 🌙']]){hour=h;context.greet();assert.equal(element('dashboard-greeting').textContent,expected);}
window.SANIE_LOCAL_PROVIDER.first_name='';element('user-name').textContent='Your profile';context.greet();assert.equal(element('dashboard-greeting').textContent,'Good Evening 🌙');
window.SANIE_LOCAL_PROVIDER.first_name='Supabase';context.greet();assert.equal(element('dashboard-greeting').textContent,'Good Evening 🌙');
window.SANIE_LOCAL_PROVIDER.first_name='Mira';
vm.runInContext(fs.readFileSync('web/supabase-pilot/assets/website-provider.js','utf8'),context);
(async()=>{
 const auth={switchAuthTab(){},showMainApp(){element('user-name').textContent='old placeholder';}};
 await window.SanIELocalWebsite.authenticate(auth);assert.equal(element('user-name').textContent,'Mira Shrestha');
 const manager={getPeriodDates:()=>({startDate:'2026-12-01',endDate:'2026-12-31'}),showLoading(){}};
 window.SanIELocalWebsite.request=async()=>{throw Error('synthetic outage');};
 await window.SanIELocalWebsite.loadDashboard(manager);assert.equal(created,0,'normal mode must not create a diagnostic banner');
 window.SANIE_LOCAL_PROVIDER.debug=true;await window.SanIELocalWebsite.loadDashboard(manager);assert(created>0);assert.match(element('dashboard-provider-status').textContent,/Supabase reads unavailable/);
 console.log('PASS first-name/time-based and neutral greetings, full profile-menu name, hidden normal diagnostics and enabled debug diagnostics');
})().catch(error=>{console.error(error);process.exitCode=1;});
