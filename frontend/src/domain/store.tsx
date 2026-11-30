import {createContext,useContext,useState,type ReactNode} from 'react';
import U from './unified-model.js';
import type {DemoState,Account} from './types';
interface Store {state:DemoState; actor:Account; switchAccount:(id:string)=>void; run:(action:(draft:DemoState,id:string)=>unknown,message:string)=>boolean; feedback:string;failed:boolean;reset:()=>void; clear:()=>void}
const Context=createContext<Store|null>(null);
export function DemoProvider({children}:{children:ReactNode}) {
 const [state,setState]=useState(()=>U.seed());const [id,setId]=useState('S1');const [feedback,setFeedback]=useState('');const [failed,setFailed]=useState(false);
 function clear(){setFeedback('');setFailed(false)}
 function run(action:(draft:DemoState,id:string)=>unknown,message:string){try{const draft=structuredClone(state);action(draft,id);setState(draft);setFeedback(message);setFailed(false);return true}catch(e){setFeedback(e instanceof Error?e.message:'Action failed');setFailed(true);return false}}
 function switchAccount(next:string){U.C.account(next);setId(next);clear()}
 function reset(){setState(U.seed());setId('S1');setFeedback('Demo reset.');setFailed(false)}
 return <Context.Provider value={{state,actor:U.C.account(id),switchAccount,run,feedback,failed,reset,clear}}>{children}</Context.Provider>
}
export function useDemo(){const value=useContext(Context);if(!value)throw Error('DemoProvider required');return value}
export const money=(cents:number)=>new Intl.NumberFormat('en-ZA',{style:'currency',currency:'ZAR'}).format(cents/100);
export const name=(id:string)=>U.C.account(id).name;
