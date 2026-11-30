// No real business endpoints or credentials are used by the frontend in DEV02.
export type HealthResult={ok:boolean;message:string};
export async function checkBackend():Promise<HealthResult>{
 if(!import.meta.env.DEV)return {ok:false,message:'Use the local Vite development server to check Laravel.'};
 try{const response=await fetch('/up',{signal:AbortSignal.timeout(5000),cache:'no-store'});return {ok:response.ok,message:response.ok?'Laravel HTTP health endpoint responded.':`Laravel returned HTTP ${response.status}.`}}
 catch{return {ok:false,message:'Laravel unavailable. Start the backend on port 8000.'}}
}
export interface ApiError {message:string; errors?:Record<string,string[]>}
