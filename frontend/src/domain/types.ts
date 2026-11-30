export type Role = 'Shipper'|'Transporter'|'Driver'|'Broker'|'Super admin'|'Reviewer';
export type ShipmentStatus = 'Booked'|'Assigned'|'Collected'|'In transit'|'Arrived'|'Delivered'|'Closed';
export interface Account {id:string; name:string; role:Role; carrier?:string; eligible?:boolean}
export interface Load {id:string; owner:string; from:string; to:string; cargo:string; weight:number; vehicle:string; budget:number; collection:string; delivery:string; notes:string; status:'Open'|'Booked'|'Cancelled'; created:string}
export interface QuoteVersion {number:number; amount:number; terms:string; expires:string; created:string}
export interface Quote {id:string; load:string; carrier:string; status:string; versions:QuoteVersion[]; requests:{target:number; note:string; version:number; at:string}[]}
export interface Booking {id:string; shipment:string; load:string; shipper:string; carrier:string; amount:number; status:ShipmentStatus}
export interface Vehicle {id:string; carrier:string; type:string; capacity:number; eligible:boolean}
export interface Assignment {shipment:string; driver:string; vehicle:string; inspection:null|{checks:string[];notes:string;at:string};pod:null|{recipient:string;reference:string;sample:boolean;at:string}}
export interface Mandate {id:string;customer:string;broker:string;status:string;cap:number;bps:number;expires:string;permissions:string[];reason:string}
export interface Contract {id:string;booking:string;customer:string;carrierOrg:string;carrier:number;fee:number;total:number;bps:number}
export interface Verification {id:string;status:string;version:number;evidence:string[]}
export interface Audit {id:string;actor:string;action:string;target:string;reason:string;at:string}
export interface Dispute {id:string;shipment:string;owner:string;category:string;description:string;status:string}
export interface Incident {id:string;shipment:string;category:string;notes:string;status:string}
export interface DemoState {loads:Load[];quotes:Quote[];bookings:Booking[];vehicles:Vehicle[];assignments:Assignment[];mandates:Mandate[];contracts:Contract[];verifications:Verification[];audit:Audit[];disputes:Dispute[];incidents:Incident[];suspended:string[];settings:{paused:boolean};driveEvents:{shipment:string;actor:string;title:string;at:string}[]}
export interface LoadInput {from:string;to:string;cargo:string;weight:number;vehicle:string;budget:number;collection:string;delivery:string;notes:string;customer?:string}
export interface RateInput {amount:number;terms:string}
export type OperationArgs = [action:'assign',shipment:string,vehicle:string,driver:string]|[action:'inspect',shipment:string,checks:string[],notes:string,safe:boolean]|[action:'advance',shipment:string,next:string,safe:boolean]|[action:'pod',shipment:string,recipient:string,reference:string,safe:boolean]|[action:'confirm'|'close',shipment:string]|[action:'incident',shipment:string,category:string,notes:string,safe:boolean]|[action:'resolve',incident:string,notes:string];
