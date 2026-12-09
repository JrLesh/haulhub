// Presentation only: never use formatted values as API payloads or identifiers.
const dateFields=new Set(['created_at','updated_at','issued_at','booked_at','reviewed_at','verified_at','email_verified_at','expires_at','read_at','occurred_at','scanned_at','reserved_from','reserved_until','window_start','window_end','valid_from','valid_until','submitted_at','accepted_at','revoked_at','resolved_at','published_at','completed_at','cancelled_at','collected_at','delivered_at','arrived_at','sent_at','last_attempt_at','next_attempt_at']);
const moneyFields=new Set(['amount','freight_amount','platform_fee','tax_amount','total_amount','net_adjustments','net_settlements','outstanding_amount','issued','adjustments','settlements','outstanding','booked_fees']);
const stateFields=new Set(['status','scan_state','event_type','from_status','to_status','schedule_timing','demo_kind']);
const dateFormat=new Intl.DateTimeFormat('en-ZA',{timeZone:'Africa/Johannesburg',day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'});
const currencyFormat=new Intl.NumberFormat('en-ZA',{style:'currency',currency:'ZAR',minimumFractionDigits:2,maximumFractionDigits:2});
export function humanLabel(value:string):string{return value.replaceAll('_',' ').replace(/\b(uuid|id|pod|api|zar|sast)\b/gi,x=>x.toUpperCase()).replace(/^./,x=>x.toUpperCase());}
export function statusTone(value:string):string{const s=value.toLowerCase().replaceAll(' ','_');return ['approved','open','closed','accepted','delivered','active','paid','clean','on_time'].includes(s)?'green':['pending','pending_review','investigating','assigned','submitted','part_paid','quarantined','late','early','invoiced'].includes(s)?'amber':['rejected','suspended','cancelled','revoked','failed','disputed','expired'].includes(s)?'red':'neutral';}
export function formatDate(value:string):string{
 // PostgreSQL can return a space separator and +00 offset; only explicit offsets are converted.
 if(!/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::?\d{2})?)$/.test(value))return value;
 const iso=value.replace(' ','T').replace(/([+-]\d{2})$/,'$1:00').replace(/([+-]\d{2})(\d{2})$/,'$1:$2');
 const d=new Date(iso);return Number.isFinite(d.getTime())?dateFormat.format(d)+' SAST':value;
}
export function formatMoney(value:unknown):string{
 if(typeof value!=='string'&&typeof value!=='number')return '—';
 const s=String(value);if(!/^-?\d{1,12}(?:\.\d{1,2})?$/.test(s))return s;
 return currencyFormat.format(Number(s));
}
export function isStateField(key:string){return stateFields.has(key);}
export function formatField(key:string,value:string|number,currency:unknown):string{
 if(dateFields.has(key)&&typeof value==='string')return formatDate(value);
 if(moneyFields.has(key)&&currency==='ZAR')return formatMoney(value);
 if(isStateField(key)&&typeof value==='string')return humanLabel(value);
 return String(value);
}
