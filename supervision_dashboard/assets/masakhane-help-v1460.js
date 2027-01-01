/* V1460 readable pages: turn long noncritical explanations into accessible ? help.
 * No external libraries, network calls, source manipulation, or automatic page reload.
 */
(()=>{'use strict';
  const selectors=['.ch109-progress-note','.ch109-private','.ch111-explanation'];
  const addTip=(el,label)=>{
    if(el.dataset.msk1460Help==='1'||!el.textContent.trim())return;
    el.dataset.msk1460Help='1';
    const wrapper=document.createElement('div');wrapper.className='msk1460-inline-help';
    const text=document.createElement('span');text.textContent=label;
    const details=document.createElement('details');details.className='msk1460-help';
    const summary=document.createElement('summary');summary.textContent='?';summary.setAttribute('aria-label','More information: '+label);
    summary.title='Click or hover for explanation';
    const description=document.createElement('div');description.className='msk1460-help-content';
    el.parentNode.insertBefore(wrapper,el);
    description.appendChild(el);el.style.display='';el.hidden=false;
    details.appendChild(summary);details.appendChild(description);
    wrapper.appendChild(text);wrapper.appendChild(details);
    let hoverOpened=false;
    let pinned=false;
    details.addEventListener('pointerenter',e=>{
      if(e.pointerType==='mouse'&&!pinned&&!details.open){hoverOpened=true;details.open=true;}
    });
    summary.addEventListener('click',e=>{
      if(hoverOpened){ // click pins the open hint instead of closing a hover-opened hint
        e.preventDefault();hoverOpened=false;pinned=true;details.open=true;
      } else if(pinned) pinned=false; // normal second click closes it
    });
    details.addEventListener('pointerleave',e=>{
      if(e.pointerType==='mouse'&&hoverOpened&&!pinned){hoverOpened=false;details.open=false;}
    });
  };
  const shorten=()=>{
    document.querySelectorAll(selectors.join(',')).forEach(el=>{
      const t=el.textContent.trim();
      if(t.length<110)return;
      const label=el.matches('.ch109-progress-note')?'Completion criteria':el.matches('.ch109-private')?'Contact matching':'Calculation details';
      addTip(el,label);
    });
    document.querySelectorAll('#main-content .notice:not(.warning):not(.error)').forEach(el=>{
      const t=el.textContent.trim();
      if(t.includes('Recording time and usable-audio completion are different')||t.includes('Earlier WhatsApp completion messages')) {
        addTip(el,'Recorded time vs usable audio');
      }
    });
    // Collapse long explanatory subtitles, but never collapse warnings, field labels or errors.
    document.querySelectorAll('#main-content .panel-head p').forEach(el=>{
      if(el.textContent.trim().length>230)addTip(el,'About this section');
    });
  };
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',shorten,{once:true});
  else shorten();
})();
