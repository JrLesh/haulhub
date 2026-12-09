export type Row = Record<string, unknown>;
export type Grant = {organisation_id:string; organisation_name:string; kind:string; role:string; permission:string};
export type Profile = {user:{id:string; email:string; full_name:string; email_verified:boolean}; memberships:Grant[]};
export type Workspace = {id:string; name:string; role:string; permissions:string[]};
export class ApiError extends Error {
  status:number;requestId?:string;details?:unknown;
  constructor(status:number,message:string,requestId?:string,details?:unknown){super(message);this.name='ApiError';this.status=status;this.requestId=requestId;this.details=details;}
}
export function object(v:unknown):Row {return v && typeof v==='object' && !Array.isArray(v)?v as Row:{};}
export function rows(v:unknown):Row[]{return Array.isArray(v)?v.filter(x=>x && typeof x==='object' && !Array.isArray(x)) as Row[]:[];}
export function str(v:unknown):string{return typeof v==='string'||typeof v==='number'?String(v):'';}
export function workspaces(grants:Grant[]):Workspace[]{
 const by=new Map<string,Workspace>();
 for(const g of grants){if(!g.organisation_id||!g.role)continue;const k=g.organisation_id+':'+g.role;const w=by.get(k)??{id:g.organisation_id,name:g.organisation_name,role:g.role,permissions:[]};if(!w.permissions.includes(g.permission))w.permissions.push(g.permission);by.set(k,w);}
 return [...by.values()].filter(w=>w.permissions.includes('workspace.access')||w.permissions.includes('platform.access')||(w.role==='financial_reviewer'&&w.permissions.includes('finance.review')));
}
export const segment=(s:string)=>{if(!s||s==='.'||s==='..'||/[\/\\]/.test(s))throw new Error('Invalid record identifier.');return encodeURIComponent(s);};
export function uuid(){return crypto.randomUUID();}
// Local South African civil time is explicitly +02:00; no browser timezone guessing.
export function saDate(s:string){if(!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(s))throw new Error('Enter a date and time.');return s+(s.length===16?':00':'')+'+02:00';}
export function endpoint(path:string){if(!path.startsWith('/')||path.startsWith('//')||path.includes('\\')||path.includes('#')||/[\r\n]/.test(path)||/(^|\/)(?:\.|%2e){1,2}(?:\/|\?|$)/i.test(path.split('?')[0]))throw new Error('Invalid API path');return '/api/v1'+path;}
export type Options={method?:'GET'|'POST'|'PATCH'|'PUT'|'DELETE';body?:Row|FormData;key?:string;signal?:AbortSignal;publicAuth?:boolean};
export async function api<T=Row>(path:string,options:Options={}):Promise<T>{
 const method=options.method??'GET';const headers:Record<string,string>={Accept:'application/json'};
 if(method!=='GET'){
   const csrf=await api<{csrf_token:string}>('/auth/csrf',{signal:options.signal,publicAuth:true});
   if(typeof csrf.csrf_token!=='string'||!csrf.csrf_token)throw new Error('Missing CSRF token.');
   headers['X-CSRF-TOKEN']=csrf.csrf_token;
 }
 if(options.key)headers['Idempotency-Key']=options.key;
 const multipart=options.body instanceof FormData;
 if(options.body&&!multipart)headers['Content-Type']='application/json';
 let response:Response;
 try{response=await fetch(endpoint(path),{method,headers,credentials:'same-origin',cache:'no-store',redirect:'error',signal:options.signal,body:options.body?(multipart?options.body as FormData:JSON.stringify(options.body)):undefined});}
 catch(e){if(options.signal?.aborted)throw e;throw new ApiError(0,'Cannot reach HaulHub. For a write, check the current record before retrying.');}
 let envelope:Row={};try{envelope=object(await response.json());}catch{throw new ApiError(response.status,'Unexpected API response. Check the Laravel server and Vite proxy.');}
 if(options.signal?.aborted)throw new DOMException('Request aborted','AbortError');
 if(!response.ok){const error=object(envelope.error),id=str(object(envelope.meta).request_id);if(response.status===401&&!options.publicAuth&&typeof window!=='undefined')window.dispatchEvent(new Event('haulhub:session-ended'));
 throw new ApiError(response.status,str(error.message)||`HTTP ${response.status}`,id,error.details);}
 if(!envelope.data||typeof envelope.data!=='object')throw new ApiError(response.status,'Invalid API response envelope.');
 return envelope.data as T;
}
export function errorText(e:unknown){if(!(e instanceof ApiError))return e instanceof Error?e.message:'Unexpected error.';const details=Object.entries(object(e.details)).flatMap(([k,v])=>Array.isArray(v)?v.map(x=>`${k}: ${str(x)}`):[]);const hint=e.status===409?' Refresh and review the latest version.':e.status===419?' Refresh your session; do not automatically repeat the write.':e.status===403?' Your current membership or eligibility may not allow this action.':e.status===429?' Wait before trying again.':'';return [e.message+hint,...details,e.requestId?`Request ID: ${e.requestId}`:''].filter(Boolean).join('\n');}
