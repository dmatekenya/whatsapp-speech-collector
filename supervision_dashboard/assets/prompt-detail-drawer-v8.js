/* Progressive enhancement for the candidate details panel. The close link works without JS. */
(function(){'use strict';
  var drawer=document.getElementById('tr-prompt-drawer');
  if(!drawer)return;
  var close=drawer.querySelector('[data-tr-drawer-close]');
  var previous=document.activeElement;
  drawer.focus({preventScroll:true});
  document.addEventListener('keydown',function(e){
    if(e.key==='Escape'&&close){e.preventDefault();close.click();}
    if(e.key!=='Tab')return;
    var els=Array.prototype.slice.call(drawer.querySelectorAll('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])'));
    if(!els.length){e.preventDefault();drawer.focus();return;}
    var first=els[0],last=els[els.length-1];
    if(e.shiftKey&&(document.activeElement===first||document.activeElement===drawer)){e.preventDefault();last.focus();}
    else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus();}
  });
})();
