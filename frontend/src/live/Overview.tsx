import {Card,Metric,Page} from '../components/ui';
import {Resource,LiveStatus} from './ui';
import {FinancialSummary} from './workspaces';
import {rows,str,segment,type Workspace} from './api';
import {formatField,humanLabel} from './presentation';
const descriptions:Record<string,string>={loads:'Publish freight or discover available loads.',bookings:'Review confirmed bookings and track shipments.',fleet:'Manage vehicles, drivers and credentials.',dispatch:'Allocate compliant assets to booked freight.',jobs:'View and progress your assigned jobs.',finance:'Review invoice and settlement records.',command:'Review authorised platform operations.',organisation:'Manage organisation information and access.',notifications:'Read your authorised notifications.',onboarding:'Create or join another organisation.'};
export function Overview({w,roleName,nav,navigate,userName}:{w:Workspace;roleName:string;nav:[string,string][];navigate:(view:string)=>void;userName:string}){
 const base='/organisations/'+segment(w.id), has=(key:string)=>nav.some(([k])=>k===key);
 const collection=has('bookings')?'bookings':has('jobs')?'jobs':null;
 return <Page eyebrow="Workspace / Overview" title={roleName+' overview'} subtitle={w.name}>
 <section className="live-welcome"><p className="eyebrow">YOUR OPERATIONS WORKSPACE</p><h2>Welcome, {userName}</h2><p>Manage your authorised freight operations from one place.</p><span className="live-role">{roleName} · Development environment</span></section>
 {w.permissions.includes('command.manage')&&<Resource title="Platform operations" path={'/admin/command/'+segment(w.id)+'/overview'} detail={r=><div className="metrics live-full">{Object.entries(r).map(([k,v])=><Metric key={k} label={humanLabel(k)} value={str(v)||'—'} detail="Live database count"/>)}</div>}/>}
 {w.role==='financial_reviewer'&&w.permissions.includes('finance.review')&&<FinancialSummary path={'/admin/finance/'+segment(w.id)+'/report'}/>}
 {collection&&<Resource title={collection==='bookings'?'Recent bookings':'Assigned jobs'} path={base+(collection==='bookings'?'/bookings':'/driver/jobs')} detail={r=><div className="stack live-full">{typeof r.total==='number'&&<Metric label={collection==='bookings'?'Total bookings':'Total assigned jobs'} value={r.total} detail="Server-reported total"/>}{rows(r[collection]).length?rows(r[collection]).slice(0,4).map((b,i)=><div className="spread live-preview" key={str(b.shipment_id)||i}><div><strong>{str(b.reference)||'Shipment'}</strong>{b.total_amount!==undefined&&<small>{formatField('total_amount',str(b.total_amount),b.currency)}</small>}</div><LiveStatus>{str(b.status)}</LiveStatus></div>):<p className="empty">No records returned.</p>}<button className="secondary" onClick={()=>navigate(collection==='bookings'?'bookings':'jobs')}>Open {collection==='bookings'?'bookings':'my jobs'}</button></div>}/>}
 <h2>Quick actions</h2><div className="cards-grid live-quick-grid">{nav.filter(([k])=>k!=='overview').map(([k,n])=><button type="button" key={k} className="live-quick" onClick={()=>navigate(k)}><strong>{n} <span aria-hidden="true">↗</span></strong><span>{descriptions[k]}</span></button>)}</div>
 <Card title="Workspace information"><p>Live data is loaded from the API. No sample records are substituted.</p><small>Organisation ID: {w.id}</small></Card>
 </Page>;
}
