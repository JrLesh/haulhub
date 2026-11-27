'use strict';
const Broker=(()=>{
const D=typeof Drive==='undefined'?require('./drive-model.js'):Drive, X=D.X;
const accounts=[{id:'B1',name:'HaulHub Broker A',role:'Broker'},...X.accounts];
const must=(x,m)=>{if(!x)throw Error(m)}, account=id=>X.get(accounts,id), now=()=>new Date().toISOString();
const role=(id,r)=>must(account(id).role===r,'Action restricted to '+r+'.');
const money=x=>{const n=Number(x);must(Number.isFinite(n)&&n>0&&n<=10000000&&Math.abs(n*100-Math.round(n*100))<1e-6,'Enter a valid amount with up to two decimal places.');return Math.round(n*100)};
const note=x=>{const t=String(x??'').trim();must(t.length&&t.length<=500,'Enter a reason (1–500 characters).');return t};
const current=(s,customer)=>s.mandates.find(m=>m.customer===customer&&m.broker==='B1'&&m.status==='Active'&&Date.parse(m.expires)>Date.now());
function log(s,actor,customer,action,ref){s.brokerEvents.unshift({actor,customer,action,ref,at:now()})}
function seed(){const s=D.seed();s.mandates=[{id:'M-001',customer:'S1',broker:'B1',status:'Active',cap:3000000,bps:500,expires:new Date(Date.now()+7*86400000).toISOString(),permissions:['publish','negotiate','award'],reason:'Sample domestic freight mandate'}];s.contracts=[];s.brokerEvents=[{actor:'S1',customer:'S1',action:'Sample mandate granted',ref:'M-001',at:now()}];s.nextMandate=2;return s}
function grant(s,id,form){role(id,'Shipper');must(!current(s,id),'Revoke the active mandate before granting a replacement.');const cap=money(form.cap),bps=Number(form.bps);must(Number.isInteger(bps)&&bps>=0&&bps<=1500,'Fee must be 0–15% in whole basis points.');const reason=note(form.reason);const days=Number(form.days);must(Number.isInteger(days)&&days>=1&&days<=30,'Validity must be 1–30 days.');const m={id:'M-'+String(s.nextMandate++).padStart(3,'0'),customer:id,broker:'B1',status:'Active',cap,bps,expires:new Date(Date.now()+days*86400000).toISOString(),permissions:['publish','negotiate',...(form.award?['award']:[])],reason};s.mandates.push(m);log(s,id,id,'Mandate granted',m.id);return m}
function revoke(s,id,mid){role(id,'Shipper');const m=X.get(s.mandates,mid);must(m.customer===id&&m.status==='Active','Only the customer can revoke its active mandate.');m.status='Revoked';log(s,id,id,'Mandate revoked',mid)}
function auth(s,id,customer,permission){role(id,'Broker');const m=current(s,customer);must(m&&m.permissions.includes(permission),'Active customer mandate with '+permission+' permission required.');return m}
function attributed(s,id,customer,action,fn,ref){const old=s.events.length;const out=fn();const added=s.events.length-old;s.events.slice(0,added).forEach(e=>{e.actor=id;e.onBehalfOf=customer;e.parties=[...new Set([...e.parties,id,customer])]});log(s,id,customer,action,ref??out.id??out.load??'');return out}
function publish(s,id,customer,f){const m=auth(s,id,customer,'publish');must(money(f.budget)<=m.cap,'Indicative budget exceeds mandate limit.');return attributed(s,id,customer,'Freight published',()=>X.publish(s,customer,f))}
function negotiate(s,id,qid,f){const q=X.get(s.quotes,qid),l=X.get(s.loads,q.load),m=auth(s,id,l.owner,'negotiate');must(money(f.amount)<=m.cap,'Requested carrier rate exceeds mandate limit.');return attributed(s,id,l.owner,'Revision requested',()=>X.negotiate(s,l.owner,qid,f),qid)}
function figures(rate,bps){must(Number.isSafeInteger(rate)&&rate>0&&Number.isInteger(bps)&&bps>=0&&bps<=1500,'Invalid fee inputs.');const fee=Math.round(rate*bps/10000);return {carrier:rate,fee,total:rate+fee}}
function award(s,id,qid,version){const q=X.get(s.quotes,qid),l=X.get(s.loads,q.load),m=auth(s,id,l.owner,'award'),v=q.versions.at(-1),f=figures(v.amount,m.bps);must(f.total<=m.cap,'Carrier rate plus brokerage fee exceeds mandate limit.');const b=attributed(s,id,l.owner,'Booking awarded',()=>X.award(s,l.owner,qid,version));const c=Object.freeze({id:'CT-'+l.id.slice(3),booking:b.id,customer:l.owner,carrierOrg:q.carrier,mandate:m.id,quote:qid,version:v.number,bps:m.bps,...f,created:now()});s.contracts.push(c);return c}
const customers=(s,id)=>{role(id,'Broker');return X.accounts.filter(a=>a.role==='Shipper'&&s.mandates.some(m=>m.customer===a.id&&m.broker===id))};
const loads=(s,id)=>{role(id,'Broker');return s.loads.filter(l=>!!current(s,l.owner))};
const contracts=(s,id)=>account(id).role==='Broker'?s.contracts:s.contracts.filter(c=>c.customer===id);
const visibleEvents=(s,id)=>s.brokerEvents.filter(e=>id==='B1'||e.customer===id);
return {D,X,accounts,account,seed,current,grant,revoke,auth,publish,negotiate,award,figures,customers,loads,contracts,visibleEvents};})();
if(typeof module!=='undefined')module.exports=Broker;
