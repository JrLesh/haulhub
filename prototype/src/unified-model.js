'use strict';
const Unified=(()=>{
 const C=typeof Command==='undefined'?require('./command-model.js'):Command, {X,D,B}=C;
 const must=(v,m)=>{if(!v)throw Error(m)};
 function seed(){const s=C.seed();s.vehicles.forEach(v=>v.carrier='C1');s.vehicles.push({id:'DEMO-201',carrier:'C2',type:'Flatbed',capacity:14000,eligible:true},{id:'DEMO-202',carrier:'C2',type:'Interlink',capacity:34000,eligible:true},{id:'DEMO-301',carrier:'C3',type:'Flatbed',capacity:18000,eligible:true});return s;}
 const role=id=>C.account(id).role;
 const guard=(s,id,roles)=>{must(C.active(s,id),'Account suspended.');must(roles.includes(role(id)),'Action not permitted.');};
 const market=(s,id,roles)=>{guard(s,id,roles);must(!s.settings.paused,'New marketplace activity is paused.');};
 const load=(s,id)=>X.get(s.loads,id),qload=(s,q)=>load(s,X.get(s.quotes,q).load);
 const customer=(s,id)=>must(C.active(s,id),'Customer account suspended.');
 function carrier(s,id,fn){must(C.eligible(s,id),'Approved, active carrier required.');let a=X.account(id),old=a.verified;a.verified=true;try{return fn()}finally{a.verified=old}}
 function revise(s,id,q,f){market(s,id,['Transporter']);customer(s,qload(s,q).owner);return carrier(s,id,()=>X.revise(s,id,q,f));}
 function withdraw(s,id,q){guard(s,id,['Transporter']);return X.withdraw(s,id,q);}
 function negotiate(s,id,q,f){market(s,id,['Shipper','Broker']);customer(s,qload(s,q).owner);return role(id)==='Broker'?B.negotiate(s,id,q,f):X.negotiate(s,id,q,f);}
 function publish(s,id,f){market(s,id,['Shipper','Broker']);if(role(id)==='Broker'){customer(s,f.customer);return B.publish(s,id,f.customer,f);}return C.publish(s,id,f);}
 function award(s,id,q,v){return C.award(s,id,q,v)}
 function grant(s,id,f){guard(s,id,['Shipper']);must(C.active(s,'B1'),'Broker suspended.');return B.grant(s,id,f)}
 function revoke(s,id,m){guard(s,id,['Shipper']);return B.revoke(s,id,m)}
 function ops(s,id,action,...args){guard(s,id,['Shipper','Transporter','Driver']);if(action==='assign'){must(C.eligible(s,id),'Approved carrier required for dispatch.');must(C.active(s,args[2]),'Driver account suspended.');}if(action==='close')must(!s.disputes.some(c=>c.shipment===args[0]&&c.status!=='Resolved'),'Resolve open disputes before closure.');return D[action](s,id,...args)}
 const visible=(s,id)=>role(id)==='Driver'||role(id)==='Transporter'||role(id)==='Shipper'?D.visible(s,id):[];
 const match=(s,id,l)=>C.eligible(s,id)&&s.vehicles.some(v=>v.carrier===id&&v.eligible&&v.type===l.vehicle&&v.capacity>=l.weight&&!D.busy(s,'vehicle',v.id));
 function addVehicle(s,id,f){guard(s,id,['Transporter']);const key=String(f.id||'').trim().toUpperCase(),capacity=Number(f.capacity);must(/^DEMO-[A-Z0-9-]{1,20}$/.test(key)&&!s.vehicles.some(v=>v.id===key),'Use a unique DEMO- vehicle ID.');must(X.types.includes(f.type)&&Number.isInteger(capacity)&&capacity>0&&capacity<=34000,'Invalid vehicle type or capacity.');s.vehicles.push({id:key,carrier:id,type:f.type,capacity,eligible:false});}
 function fleetStatus(s,id,vid,v){guard(s,id,['Transporter']);const a=X.get(s.vehicles,vid);must(a.carrier===id&&!D.busy(s,'vehicle',vid),'Vehicle is not owned or is assigned.');must(v===false,'Eligibility requires independent review; cannot self-approve.');a.eligible=false;}
 return {C,X,D,B,seed,role,guard,market,revise,withdraw,negotiate,publish,award,grant,revoke,ops,visible,match,addVehicle,fleetStatus};})();
if(typeof module!=='undefined')module.exports=Unified;
