'use strict';
// V51: conditional Tier 3 fields. Keep native required validation consistent
// with the server; disabled hidden controls are excluded from form submission.
(()=>{
 const form=document.querySelector('[data-tier3-form]');
 if(!form)return;
 const decision=form.querySelector('[data-tier3-decision]');
 const reasonGroup=form.querySelector('[data-rejection-reason]');
 const reason=form.querySelector('[data-tier3-reason]');
 const noteGroup=form.querySelector('[data-tier3-note]');
 const note=form.querySelector('[data-tier3-note-input]');
 const noteLabel=form.querySelector('[data-tier3-note-label]');
 const grid=form.querySelector('[data-tier3-grid]');
 if(!decision||!reasonGroup||!reason||!noteGroup||!note||!noteLabel)return;
 const sync=()=>{
  const rejected=decision.value==='reject';
  const other=rejected&&reason.value==='other';
  const flag=decision.value==='flag';
  const noteVisible=other||flag;
  reasonGroup.hidden=!rejected;
  reasonGroup.style.display=rejected?'':'none';
  reason.disabled=!rejected;
  reason.required=rejected;
  noteGroup.hidden=!noteVisible;
  noteGroup.style.display=noteVisible?'':'none';
  note.disabled=!noteVisible;
  note.required=noteVisible;
  note.minLength=flag?5:1;
  noteLabel.textContent=flag?'Online follow-up note (required for flag)':'Supervisor note (explain Other rejection reason)';
  note.placeholder=flag?'Enter a follow-up note (5–500 characters).':'Explain the Other rejection reason.';
  if(grid)grid.style.gridTemplateColumns=rejected?'':'minmax(0,1fr)';
 };
 decision.addEventListener('change',sync);
 reason.addEventListener('change',sync);
 sync();
})();
