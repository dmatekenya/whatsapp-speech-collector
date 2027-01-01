/* Masakhane V1470: collapse long noncritical notes, preserve warnings and labels. */
(()=>{'use strict';
  let busy=false;
  function compact(node,label){
    if(!node||node.dataset.msk1470Help==='1'||node.closest('.msk1470-help'))return;
    if(!node.textContent||node.textContent.trim().length<90)return;
    node.dataset.msk1470Help='1';
    const wrap=document.createElement('div');wrap.className='msk1470-hint';
    const caption=document.createElement('span');caption.textContent=label;
    const info=document.createElement('details');info.className='msk1470-help';
    const trigger=document.createElement('summary');trigger.textContent='?';trigger.title='Click to read more';trigger.setAttribute('aria-label','More information: '+label);
    const content=document.createElement('div');content.className='msk1470-help-popover';
    node.parentNode.insertBefore(wrap,node);
    content.appendChild(node);info.append(trigger,content);wrap.append(caption,info);
    // Native <details> supports keyboard and tap. Desktop hover is CSS-only.
  }
  function scan(){
    const main=document.querySelector('#main-content');if(!main||busy)return;
    busy=true;
    try{
      // Existing contributor notice can have several different CSS classes by release.
      // Find its exact text via a text-node walker rather than a brittle class name.
      const walker=document.createTreeWalker(main,NodeFilter.SHOW_TEXT);
      let textNode;
      while((textNode=walker.nextNode())){
        const t=(textNode.textContent||'').trim();
        if(!t.includes('Recording time and usable-audio completion are different') && !t.includes('Earlier WhatsApp completion messages'))continue;
        const parent=textNode.parentElement;
        if(!parent||parent.closest('.msk1470-help'))continue;
        const box=parent.closest('.notice,.ch109-progress-note,.ch107-difference,.ch111-difference')||parent.closest('p,div');
        if(box && !box.closest('.msk1470-help') && !box.closest('.panel-head'))compact(box,'Recorded versus usable audio');
      }
      main.querySelectorAll('.ch109-progress-note,.ch109-private,.ch111-explanation').forEach(el=>{
        if(el.closest('.notice.warning,.notice.error'))return;
        const label=el.matches('.ch109-progress-note')?'Completion criteria':el.matches('.ch109-private')?'Contact matching':'Calculation details';
        compact(el,label);
      });
      main.querySelectorAll('.panel-head p').forEach(el=>{
        if(el.textContent.trim().length>210)compact(el,'About this section');
      });
    }finally{busy=false;}
  }
  const init=()=>{
    scan();
    const main=document.querySelector('#main-content');
    if(main){
      let queued=false;
      new MutationObserver(()=>{
        if(queued)return;
        queued=true;
        requestAnimationFrame(()=>{queued=false;scan();});
      }).observe(main,{subtree:true,childList:true});
    }
  };
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();
