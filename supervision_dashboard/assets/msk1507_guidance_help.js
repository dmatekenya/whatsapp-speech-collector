/* Masakhane V1507 — unobtrusive contextual help across authenticated UI pages.
 * Only optional explanations are converted. Critical notices, errors,
 * availability states, field instructions and all data values remain visible.
 * The text is held intact and available by click, keyboard, or hover.
 */
(()=>{'use strict';
  if(window.__msk1507HintsReady)return;
  window.__msk1507HintsReady=true;

  const ROOT='main.content, main[role="main"], main, [role="main"], .content';
  const BLOCKED='[data-msk1507-help], .msk1507-help-trigger, .msk1507-help-popover, '
    + '.notice.warning, .notice.error, .notice.success, .alert, [role="alert"], '
    + '[aria-live="assertive"], .error, .validation-error, .form-error, '
    + '.pill, .badge, label, button, select, option, textarea, '
    + '.audio-player, .audio-status, .toast, nav, header, footer, table, '
    + '[data-audio-message], .msk1501-history';
  const METRIC='.metric-desc, .metric-description, .stat-desc, .stat-description, '
    + '.summary-desc, .summary-description, .kpi-desc, .kpi-description';
  const HINTS='p.hint, p.help-text, .helper-text, .help-text, .small-hint, '
    + '.msk1480-goal-note, .msk1455-private-note, .msk1455-contact-source, '
    + '.field-help, .field-hint, p.tiny, p.muted, .panel-head p, '
    + '.chart-caption, .chart-description, .chart-subtitle, .section-caption, '
    + '.section-description, .panel-description, .overview-explainer, '
    + '.collection-explainer, .explainer, .hint, .info-note';
  const GUIDANCE=/(based on verified|recording.level cohort membership|existing sampling allocations|registering a new cohort|does not silently change|approved sampled allocation|recorded and final gold|selected cohorts|collected follows|usable follows|last successful metadata sync|for the selected collection|final gold\/silver|contributor targets|\bqc fields are read.only\b|quality statuses|scope of the|not calculated for pilot|the sampling allocation|are shown separately|this section shows|this chart shows|calculated from|only counts|these totals|verified production metadata|the filter appears immediately|enrollment.level recording membership|new recording totals|no verified main.collection cohort mapping|automated qc on|scored from the synchronized|confirmed supervisor decisions|current synchronized final qc|stored, non.duplicate|not yet gold\/silver|recorded speech and|pilot and subsequent cohorts)/i;
  const STATUS=/^(?:no (?:recordings?|results?|items?|audio|independent|matching|more)|nothing to review|all assigned reviews completed|recording not accessible|audio ready|saved successfully|session (?:expired|interrupted)|failed to|unable to|access denied|password|please (?:sign in|retry)|your (?:session|account)|current tier 3 decision|you must|error:|warning:|submitted|pending confirmation)/i;
  const INPUT_CONTAINER='form, [contenteditable="true"], .table-scroll, [role="grid"]';
  const rendered = new WeakSet();
  const triggerToText = new WeakMap();
  let popover=null, active=null, hoverClose=0, scanScheduled=false;
  const normalize=s=>String(s||'').replace(/\s+/g,' ').trim();
  const root=()=>document.querySelector(ROOT)||document.body;
  function unsafe(el){
    if(!el || !el.isConnected || rendered.has(el))return true;
    if(el.closest(BLOCKED))return true;
    if(el.closest(INPUT_CONTAINER) && !el.matches('.field-help,.field-hint,.help-text,.helper-text'))return true;
    if(el.querySelector('button,input,select,textarea,table,a[href],audio,video,[role="button"]'))return true;
    if(el.matches('h1,h2,h3,h4,h5,h6,.metric-value,.metric-label,.stat-value,.stat-label'))return true;
    return false;
  }
  function qualifies(el, force=false){
    if(unsafe(el))return false;
    const msg=normalize(el.textContent);
    if(msg.length<9 || msg.length>850 || STATUS.test(msg))return false;
    if(force)return true;
    if(GUIDANCE.test(msg))return true;
    if(el.matches(METRIC))return true;
    if(el.matches('.hint,.help-text,.helper-text,.small-hint,.field-help,.field-hint'))return msg.length>=14;
    if(el.matches('p.muted,p.tiny,.chart-caption,.chart-description,.chart-subtitle,.panel-head p,.section-caption,.section-description,.panel-description')){
      return msg.length>=36 && /\b(is|are|includes?|excludes?|shows?|follows?|applies?|based|calculated|counts?|recorded|selected|verified|stored|assigned|synchronized|review|sampling|collection|target|audio|reports?|duration)\b/i.test(msg);
    }
    return false;
  }
  function makePopover(){
    if(popover)return popover;
    popover=document.createElement('aside');
    popover.id='msk1507-hint-popover';
    popover.className='msk1507-help-popover';
    popover.setAttribute('role','tooltip');
    popover.setAttribute('aria-live','polite');
    popover.hidden=true;
    document.body.appendChild(popover);
    popover.addEventListener('pointerenter',()=>clearTimeout(hoverClose));
    popover.addEventListener('pointerleave',()=>scheduleClose());
    return popover;
  }
  function position(){
    if(!active||!popover||popover.hidden)return;
    const box=active.getBoundingClientRect();
    const p=popover.getBoundingClientRect();
    let left=Math.max(12,Math.min(box.left-5,window.innerWidth-p.width-12));
    let top=box.bottom+10;
    if(top+p.height>window.innerHeight-10)top=Math.max(10,box.top-p.height-10);
    popover.style.left=left+'px';
    popover.style.top=top+'px';
  }
  function show(trigger){
    clearTimeout(hoverClose);
    const tip=triggerToText.get(trigger);
    if(!tip)return;
    if(active && active!==trigger)active.setAttribute('aria-expanded','false');
    active=trigger;
    const p=makePopover();
    p.textContent=tip;
    p.hidden=false;
    trigger.setAttribute('aria-expanded','true');
    position();
  }
  function close(){
    clearTimeout(hoverClose);
    if(active)active.setAttribute('aria-expanded','false');
    active=null;
    if(popover)popover.hidden=true;
  }
  function scheduleClose(){clearTimeout(hoverClose);hoverClose=setTimeout(close,180)}
  function convert(el){
    if(!qualifies(el))return;
    let tip=normalize(el.textContent);
    // Escape no HTML: explanatory text is treated strictly as textContent.
    rendered.add(el);
    const marker=document.createElement('span');
    marker.className='msk1507-help-trigger';
    marker.setAttribute('role','button');
    marker.setAttribute('tabindex','0');
    marker.setAttribute('aria-haspopup','true');
    marker.setAttribute('aria-expanded','false');
    marker.setAttribute('aria-controls','msk1507-hint-popover');
    marker.setAttribute('aria-label','More information: '+tip);
    marker.title='More information';
    marker.textContent='?';
    el.replaceChildren(marker);
    el.classList.add('msk1507-hintized');
    el.setAttribute('data-msk1507-help','true');
    triggerToText.set(marker,tip);
  }
  function scan(){
    scanScheduled=false;
    const parent=root();
    if(!parent)return;
    // A broad but bounded set of optional helper/metric slots across modules.
    parent.querySelectorAll(METRIC+','+HINTS).forEach(convert);
    // Phrases with no helper class: exact, known overview and cohort descriptions.
    const iterator=document.createTreeWalker(parent,NodeFilter.SHOW_TEXT);
    const textNodes=[];
    while(iterator.nextNode()){
      const node=iterator.currentNode;
      const message=normalize(node.nodeValue);
      if(message.length<34 || message.length>800 || !GUIDANCE.test(message))continue;
      const el=node.parentElement;
      if(!el || el.closest(BLOCKED) || el.closest(INPUT_CONTAINER) || el.closest('.msk1507-hintized')
         || el.closest('h1,h2,h3,h4,h5,h6,a[href],button,nav,header,footer,table,.metric-value,.metric-label'))continue;
      // Do not remove labels, values, or rich nested controls. Text-only span.
      textNodes.push(node);
      if(textNodes.length>=90)break;
    }
    textNodes.forEach(node=>{
      if(!node.isConnected || !GUIDANCE.test(normalize(node.nodeValue)))return;
      const wrapper=document.createElement('span');
      wrapper.className='msk1507-text-help';
      wrapper.textContent=node.nodeValue;
      node.parentNode.replaceChild(wrapper,node);
      convert(wrapper);
    });
  }
  function queueScan(){if(scanScheduled)return;scanScheduled=true;requestAnimationFrame(scan)}
  document.addEventListener('click',e=>{
    const trigger=e.target.closest?.('.msk1507-help-trigger');
    if(trigger){
      e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();
      show(trigger);
    }else if(!e.target.closest?.('.msk1507-help-popover'))close();
  },true);
  document.addEventListener('keydown',e=>{
    const trigger=e.target.closest?.('.msk1507-help-trigger');
    if(e.key==='Escape' && active){e.preventDefault();const was=active;close();was.focus();return}
    if(trigger && (e.key==='Enter'||e.key===' ')){
      e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();
      if(active===trigger && popover && !popover.hidden)close();else show(trigger);
    }
  },true);
  document.addEventListener('pointerover',e=>{
    const t=e.target.closest?.('.msk1507-help-trigger');
    if(t && e.pointerType!=='touch')show(t);
  },true);
  document.addEventListener('pointerout',e=>{
    const t=e.target.closest?.('.msk1507-help-trigger');
    if(t && e.pointerType!=='touch' && !t.contains(e.relatedTarget))scheduleClose();
  },true);
  window.addEventListener('scroll',()=>{if(active)position()},true);
  window.addEventListener('resize',position);
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',scan,{once:true});else scan();
  const observer=new MutationObserver(records=>{
    // Avoid repeated passes for only the tooltip itself.
    if(records.some(r=>!r.target.closest?.('.msk1507-help-popover')))queueScan();
  });
  observer.observe(document.documentElement,{childList:true,subtree:true});
})();
