import type {ReactNode} from 'react';
export function Page({eyebrow,title,subtitle,children}:{eyebrow:string;title:string;subtitle:string;children:ReactNode}){return <><header className="page-head"><p className="eyebrow">{eyebrow}</p><h1>{title}</h1><p>{subtitle}</p></header>{children}</>}
export function Card({title,children}:{title?:string;children:ReactNode}){return <section className="card">{title&&<h2>{title}</h2>}{children}</section>}
export function Metric({label,value,detail}:{label:string;value:string|number;detail:string}){return <Card><span className="muted">{label}</span><strong className="metric">{value}</strong><small>{detail}</small></Card>}
export function Status({children}:{children:string}){const tone=['Approved','Open','Closed','Accepted','Delivered','Active'].includes(children)?'green':['Pending','Investigating','Assigned','Submitted'].includes(children)?'amber':['Rejected','Suspended','Cancelled','Revoked'].includes(children)?'red':'neutral';return <span className={`status ${tone}`}>{children}</span>}
export function Field({label,children}:{label:string;children:ReactNode}){return <label className="field"><span>{label}</span>{children}</label>}
export function Empty({children}:{children:ReactNode}){return <p className="empty">{children}</p>}
