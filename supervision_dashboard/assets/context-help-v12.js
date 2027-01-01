(()=>{'use strict';
const ID='ux-help-v12-popover';
function init(){
  if(document.getElementById(ID))return;
  const tip=document.createElement('div');
  tip.id=ID;tip.className='ux-help-popover';tip.setAttribute('role','tooltip');tip.hidden=true;
  document.body.appendChild(tip);
  let active=null,pinned=false,closeTimer=0;
  const clean=()=>{window.clearTimeout(closeTimer);if(active){active.setAttribute('aria-expanded','false');active.removeAttribute('aria-describedby')}active=null;pinned=false;tip.hidden=true;};
  const locate=button=>{
    tip.style.left='10px';tip.style.top='10px';tip.hidden=false;
    const b=button.getBoundingClientRect(),w=tip.offsetWidth,h=tip.offsetHeight, vw=window.innerWidth,vh=window.innerHeight;
    const x=Math.max(12,Math.min(vw-w-12,b.left));
    let y=b.bottom+8;if(y+h+12>vh)y=Math.max(12,b.top-h-8);
    tip.style.left=Math.round(x)+'px';tip.style.top=Math.round(y)+'px';
  };
  const show=(button,lock)=>{
    window.clearTimeout(closeTimer);
    if(active&&active!==button)clean();
    active=button;pinned=Boolean(lock);tip.replaceChildren();
    const title=(button.dataset.helpTitle||'Help').trim(),message=(button.dataset.help||'').trim();
    if(!message)return;
    const h=document.createElement('strong');h.textContent=title;
    const p=document.createElement('p');p.textContent=message;
    tip.append(h,p);button.setAttribute('aria-expanded','true');button.setAttribute('aria-describedby',ID);locate(button);
  };
  const queueClose=()=>{if(!pinned){window.clearTimeout(closeTimer);closeTimer=window.setTimeout(()=>{if(!tip.matches(':hover'))clean()},180)}};
  function addButton(target,title,message){
    if(!target||!message||message.length<25)return null;
    if(target.querySelector&&target.querySelector('.ux-help-trigger'))return null;
    const button=document.createElement('button');button.type='button';button.className='ux-help-trigger';
    button.textContent='?';button.dataset.helpTitle=title;button.dataset.help=message;
    button.setAttribute('aria-label','Help: '+title);button.setAttribute('aria-expanded','false');target.appendChild(button);
    return button;
  }
  function skipImportant(node){
    if(!node||!node.isConnected||node.closest('[role="alert"],[aria-live],.tr-alert,.tr-error,.tr-ok,.pr-status,.notice,.alert,.error,.warning,.flash,.toast,.tr-empty,.tr-taxonomy-unavailable'))return true;
    if(node.querySelector('a,button,input,select,textarea,strong,em'))return true;
    const words=node.textContent.trim().toLowerCase();
    if(/\b(error|warning|disabled|unavailable|failed|not connected|permission denied|cannot|must|not authorized|not assigned|no records)\b/.test(words))return true;
    return false;
  }
  // Optional instructions: retain in the document, but reveal on hover, focus or click.
  const selectors=['p.hint','.photo-editor-help','.tr-edit-help','p.helper-text','.form-hint','.field-help','.ux-optional-help',
    '.page-heading p','.panel-head p','.tr-panel-head p','.pr-manage > p'];
  document.querySelectorAll(selectors.join(',')).forEach(node=>{
    if(skipImportant(node)||node.classList.contains('ux-help-managed'))return;
    const message=node.textContent.trim().replace(/\s+/g,' ');
    if(message.length<72)return;
    const section=node.closest('.page-heading,.panel-head,.tr-panel-head,.pr-manage,.form-group,.field')||node.parentElement;
    const title=section?.querySelector('h1,h2,h3,legend')||node.previousElementSibling;
    let host;
    if(title&&/^H[1-6]$|^LEGEND$/.test(title.tagName))host=title;
    else {host=document.createElement('span');host.className='ux-help-inline-host';node.parentElement.insertBefore(host,node)}
    const button=addButton(host,host.textContent.trim()||'Instructions',message);
    if(button)node.classList.add('ux-help-managed');
  });
  // Allow concise guidance for common filter controls without adding explanatory paragraphs.
  const fieldHelp={
    status:'Filter the register by review status. Changing this filter does not change any record.',
    category:'Show pictures in the selected category. The saved category is unchanged.',
    reviewer_id:'Filter records by the reviewer associated with the decision.',
    date_from:'Only show records on or after this date.',date_to:'Only show records on or before this date.',
    sort:'Change the display order without changing the records.',
    domain:'Choose the main subject of the prompt before submitting the review.',
    subdomain:'Choose the narrower subject within the selected main domain when the backend taxonomy is available.',
    note:'Record the reason for any revision, flag, rejection or other important decision.'
  };
  document.querySelectorAll('.pr-i-filters label, .tr-filters label').forEach(label=>{
    const field=label.querySelector('input[name],select[name],textarea[name]');
    if(!field||label.querySelector('.ux-help-trigger'))return;
    const key=field.getAttribute('name'),message=fieldHelp[key];if(!message)return;
    const nodes=Array.from(label.childNodes).filter(n=>n.nodeType===Node.TEXT_NODE&&n.textContent.trim());
    if(!nodes.length)return;
    const text=nodes.map(n=>n.textContent.trim()).join(' '),line=document.createElement('span');line.className='ux-help-label';line.textContent=text;
    label.insertBefore(line,nodes[0]);nodes.forEach(n=>n.remove());addButton(line,text,message);
  });
  document.querySelectorAll('button.ux-help-trigger[data-help]').forEach(button=>{
    button.setAttribute('aria-expanded','false');button.setAttribute('aria-controls',ID);
    button.addEventListener('click',e=>{e.preventDefault();e.stopPropagation();active===button&&pinned?clean():show(button,true)});
    button.addEventListener('mouseenter',()=>{if(!pinned)show(button,false)});
    button.addEventListener('mouseleave',queueClose);
    button.addEventListener('focus',()=>{if(!pinned)show(button,false)});
    button.addEventListener('blur',queueClose);
  });
  tip.addEventListener('mouseenter',()=>window.clearTimeout(closeTimer));tip.addEventListener('mouseleave',queueClose);
  document.addEventListener('pointerdown',e=>{if(active&&!tip.contains(e.target)&&!active.contains(e.target))clean()});
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&active){clean();}});
  window.addEventListener('resize',()=>{if(active)locate(active)});
  window.addEventListener('scroll',()=>{if(active)locate(active)},true);
  // Bounded thumbnail queue: only images near the viewport request a private media response.
  const previews=Array.from(document.querySelectorAll('img[data-pr-preview][data-pr-src]'));
  const waiting=[],queued=new WeakSet();let inflight=0;const limit=3;
  const drain=()=>{
    while(inflight<limit&&waiting.length){
      const img=waiting.shift();if(!img.isConnected||img.dataset.prDone)continue;
      inflight++;img.dataset.prDone='loading';
      const finish=()=>{inflight=Math.max(0,inflight-1);drain()};
      img.addEventListener('load',()=>{img.dataset.prDone='loaded';finish()},{once:true});
      img.addEventListener('error',()=>{
        img.dataset.prDone='error';img.hidden=true;
        const fallback=img.nextElementSibling;
        if(fallback&&fallback.classList.contains('pr-view-image-fallback'))fallback.hidden=false;
        finish();
      },{once:true});
      img.src=img.dataset.prSrc;
    }
  };
  const enqueue=img=>{if(queued.has(img))return;queued.add(img);waiting.push(img);drain()};
  if('IntersectionObserver'in window){
    const observer=new IntersectionObserver(entries=>{entries.forEach(e=>{if(e.isIntersecting){observer.unobserve(e.target);enqueue(e.target)}})},{rootMargin:'120px 0px',threshold:0});
    previews.forEach(img=>observer.observe(img));
  }else{previews.forEach(enqueue)}
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();