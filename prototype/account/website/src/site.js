'use strict';
const $ = (s) => document.querySelector(s);
const menu = $('.menu-toggle'), nav = $('#nav-menu');
function closeMenu(){nav.classList.remove('open');menu.setAttribute('aria-expanded','false');menu.setAttribute('aria-label','Open navigation');}
menu.addEventListener('click',()=>{const open=nav.classList.toggle('open');menu.setAttribute('aria-expanded',String(open));menu.setAttribute('aria-label',open?'Close navigation':'Open navigation');});
nav.addEventListener('click',e=>{if(e.target.closest('a'))closeMenu();});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&nav.classList.contains('open')){closeMenu();menu.focus();}});
const form=$('#enquiry'), result=$('#result'), summary=$('#summary'), shipper=$('#shipper-fields'), carrier=$('#carrier-fields');
let mode='shipper';
const today=()=>{const d=new Date();return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;};
$('#collection').min=today();
function setMode(next){mode=next==='carrier'?'carrier':'shipper';const isCarrier=mode==='carrier';shipper.hidden=shipper.disabled=isCarrier;carrier.hidden=carrier.disabled=!isCarrier;document.querySelectorAll('[data-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.mode===mode)));$('#form-title').textContent=isCarrier?'Transporter interest':'Freight enquiry';$('#form-sub').textContent=isCarrier?'Tell us about your transport business.':'Tell us about your upcoming load.';form.hidden=false;result.hidden=true;summary.replaceChildren();}
document.querySelectorAll('[data-mode]').forEach(b=>b.addEventListener('click',()=>setMode(b.dataset.mode)));
document.querySelectorAll('[data-intent]').forEach(a=>a.addEventListener('click',()=>setMode(a.dataset.intent)));
form.addEventListener('input',e=>{if(typeof e.target.setCustomValidity==='function')e.target.setCustomValidity('');});
form.addEventListener('submit',e=>{e.preventDefault();const textFields=Array.from(form.querySelectorAll('input[required]:not([type]), input[required][type=email]')).filter(x=>!x.matches(':disabled'));for(const field of textFields){if(!field.value.trim()){field.setCustomValidity('Please enter a value.');field.reportValidity();return;}}if(mode==='shipper'){const date=$('#collection');date.min=today();if(date.value<date.min){date.reportValidity();return;}}if(!form.reportValidity())return;const data=new FormData(form);const labels={company:'Company',email:'Business email',origin:'Collection',destination:'Delivery',cargo:'Cargo',weight:'Weight (kg)',collection:'Collection date',vehicle:'Vehicle preference',base:'Operating base',fleet:'Fleet size',fleetType:'Primary vehicle',notes:'Additional details'};summary.replaceChildren();for(const [key,value] of data){if(!String(value).trim())continue;const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=labels[key]||key;dd.textContent=String(value);summary.append(dt,dd);}form.hidden=true;result.hidden=false;result.focus();});
$('#edit').addEventListener('click',()=>{result.hidden=true;form.hidden=false;summary.replaceChildren();$('#company').focus();});
$('#reset').addEventListener('click',()=>{form.reset();summary.replaceChildren();setMode(mode);$('#company').focus();});

form.querySelector('button[type=submit]').disabled=false;
