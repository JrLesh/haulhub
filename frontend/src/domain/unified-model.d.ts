import type {Account,DemoState,Load,LoadInput,Quote,RateInput,Booking,Contract,Mandate,OperationArgs,Role} from './types';
declare const U:{
 seed():DemoState; role(id:string):Role; visible(s:DemoState,id:string):Booking[]; match(s:DemoState,id:string,l:Load):boolean;
 publish(s:DemoState,id:string,f:LoadInput):Load; revise(s:DemoState,id:string,q:string,f:RateInput):Quote; withdraw(s:DemoState,id:string,q:string):void; negotiate(s:DemoState,id:string,q:string,f:RateInput):unknown; award(s:DemoState,id:string,q:string,version:number):Booking|Contract;
 grant(s:DemoState,id:string,f:{cap:number;bps:number;days:number;reason:string;award:boolean}):Mandate;revoke(s:DemoState,id:string,m:string):void;ops(s:DemoState,id:string,...args:OperationArgs):unknown;
 X:{types:string[];cargo:string[];day(offset?:number):string;active(q:Quote):boolean;visibleQuotes(s:DemoState,id:string):Quote[]};
 D:{checks:string[];stages:string[];categories:string[];busy(s:DemoState,key:'vehicle'|'driver',id:string):boolean};
 B:{current(s:DemoState,id:string):Mandate|undefined;loads(s:DemoState,id:string):Load[]};
 C:{accounts:Account[];account(id:string):Account;staff(id:string):boolean;active(s:DemoState,id:string):boolean;eligible(s:DemoState,id:string):boolean;bid(s:DemoState,id:string,load:string,f:RateInput):Quote;verification(s:DemoState,id:string,target:string,decision:'Approved'|'Rejected',why:string):void;resubmit(s:DemoState,id:string):void;restrict(s:DemoState,id:string,target:string,suspend:boolean,why:string):void;pause(s:DemoState,id:string,value:boolean,why:string):void;report(s:DemoState,id:string,shipment:string,category:string,description:string):unknown;caseAction(s:DemoState,id:string,cid:string,next:'Investigating'|'Resolved',why:string):void;integrity(s:DemoState):{name:string;ok:boolean}[]};
};
export default U;
