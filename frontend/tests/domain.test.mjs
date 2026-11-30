import assert from 'node:assert/strict';
import U from '../src/domain/unified-model.js';
import {test} from 'node:test';
test('preserved unified domain workflow',()=>{const {C,X,D,B}=U;
let s=U.seed();const fail=(f,re)=>assert.throws(f,re);
C.verification(s,'A2','C3','Approved','Sample evidence reviewed');
let q=C.bid(s,'C3','HH-1046',{amount:9900,terms:'Sample quote'});
C.restrict(s,'A1','C3',true,'Sample restriction');fail(()=>U.award(s,'S1',q.id,1),/Approved, active/);C.restrict(s,'A1','C3',false,'Sample reinstatement');
U.negotiate(s,'B1','Q-301',{amount:9500,terms:'Sample request'});U.revise(s,'C1','Q-301',{amount:9500,terms:'Sample revision'});fail(()=>U.award(s,'B1','Q-301',1),/changed/);const c=U.award(s,'B1','Q-301',2);assert.equal(c.total,997500);fail(()=>U.award(s,'S1',q.id,1),/already/);
fail(()=>U.ops(s,'C1','assign','SH-1046','DEMO-201','D2'),/Vehicle/);U.ops(s,'C1','assign','SH-1046','DEMO-102','D2');fail(()=>U.ops(s,'D1','inspect','SH-1046',D.checks,'',true),/not assigned/);U.ops(s,'D2','inspect','SH-1046',D.checks,'',true);fail(()=>U.ops(s,'D2','advance','SH-1046','Collected',false),/parked/);let i=U.ops(s,'D2','incident','SH-1046','Safety concern','Sample concern',true);fail(()=>U.ops(s,'D2','advance','SH-1046','Collected',true),/Resolve/);U.ops(s,'C1','resolve',i.id,'Sample resolution');for(let next of ['Collected','In transit','Arrived'])U.ops(s,'D2','advance','SH-1046',next,true);U.ops(s,'D2','pod','SH-1046','Example Receiver','POD-01',true);U.ops(s,'S1','confirm','SH-1046');let dispute=C.report(s,'S1','SH-1046','Delivery concern','Sample issue');fail(()=>U.ops(s,'C1','close','SH-1046'),/disputes/);C.caseAction(s,'A2',dispute.id,'Investigating','Checking issue');C.caseAction(s,'A2',dispute.id,'Resolved','Sample issue resolved');U.ops(s,'C1','close','SH-1046');assert.equal(D.job(s,'SH-1046').status,'Closed');assert.equal(D.busy(s,'vehicle','DEMO-102'),false);assert(C.integrity(s).every(v=>v.ok));
// second carrier dispatch uses its own assets and shipper.
const q2=C.bid(s,'C2','HH-1050',{amount:22000,terms:'Sample'});U.award(s,'S2',q2.id,1);U.ops(s,'C2','assign','SH-1050','DEMO-202','D4');assert(D.visible(s,'D4').some(b=>b.shipment==='SH-1050'));U.revoke(s,'S1','M-001');fail(()=>U.publish(s,'B1',{customer:'S1'}),/mandate/);C.pause(s,'A1',true,'Sample maintenance');fail(()=>C.bid(s,'C2','HH-1052',{amount:29000,terms:'Sample'}),/paused/);console.log('PASS: integrated domain workflow, role guards, financial snapshot, dispute gate, second carrier dispatch');

});
