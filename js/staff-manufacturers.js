(function(){
'use strict';
const normal=s=>String(s).trim().toUpperCase();
const compact=s=>normal(s).replace(/[^A-Z0-9]/g,'');
function matchesName(names,q,letter){
 q=normal(q);const words=q.split(/\s+/).filter(Boolean);
 const letterMatch=!letter||names.some(n=>letter==='#'? !/^[A-Z]/.test(normal(n)):normal(n).startsWith(letter));
 if(!letterMatch)return false;
 if(!q)return true;
 if(q.length===1)return names.some(n=>normal(n).startsWith(q));
 return words.every(word=>names.some(n=>normal(n).includes(word)||(compact(word).length>1&&compact(n).includes(compact(word)))));
}
if(typeof module!=='undefined'&&module.exports){module.exports={matchesName};return;}
const panel=document.querySelector('[data-mf-list]');if(!panel)return;
const search=document.getElementById('mf-search'),filter=document.getElementById('mf-filter'),alphabet=document.querySelector('.mf-alphabet');
const count=document.getElementById('mf-count'),empty=document.getElementById('mf-empty'),paging=document.getElementById('mf-pagination'),prev=document.getElementById('mf-prev'),next=document.getElementById('mf-next'),pageLabel=document.getElementById('mf-page');
const rows=Array.from(panel.querySelectorAll('[data-mf-row]')).map(node=>({node,names:JSON.parse(node.dataset.names),tier:node.dataset.tier,flags:node.dataset.flags.split(' ')}));
const params=new URLSearchParams(location.search);let letter=alphabet.dataset.letter||'',page=Math.max(1,Number(params.get('page'))||1);const size=30;
function render(reset){
 if(reset)page=1;
 const selected=filter.value,q=search.value;
 const found=rows.filter(r=>matchesName(r.names,q,letter)&&(!selected||r.tier===selected||r.flags.includes(selected)));
 const pages=Math.max(1,Math.ceil(found.length/size));page=Math.min(pages,Math.max(1,Math.floor(page)));
 rows.forEach(r=>r.node.hidden=true);found.slice((page-1)*size,page*size).forEach(r=>r.node.hidden=false);
 const start=found.length?(page-1)*size+1:0,end=Math.min(page*size,found.length);
 count.textContent=`Showing ${start}–${end} of ${found.length} matching groups (${rows.length} total)`;empty.hidden=!!found.length;paging.hidden=pages<=1;prev.disabled=page<=1;next.disabled=page>=pages;pageLabel.textContent=`Page ${page} of ${pages}`;
 alphabet.querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.letter===letter)));
 const state=new URLSearchParams();if(q)state.set('q',q);if(letter)state.set('letter',letter);if(selected)state.set('filter',selected);if(page>1)state.set('page',String(page));
 const url=location.pathname+(state.toString()?'?'+state.toString():'');history.replaceState(null,'',url);
 panel.querySelectorAll('.mf-row-form').forEach(f=>{f.action=url;});
}
search.addEventListener('input',()=>{letter='';render(true);});filter.addEventListener('change',()=>render(true));
alphabet.addEventListener('click',e=>{const b=e.target.closest('button[data-letter]');if(!b)return;letter=b.dataset.letter;search.value='';render(true);});
document.querySelectorAll('[data-shortcut]').forEach(b=>b.addEventListener('click',()=>{filter.value=b.dataset.shortcut;letter='';search.value='';render(true);}));
document.getElementById('mf-reset').addEventListener('click',()=>{search.value='';filter.value='';letter='';render(true);search.focus();});
prev.addEventListener('click',()=>{page--;render(false);});next.addEventListener('click',()=>{page++;render(false);});
panel.addEventListener('submit',e=>{const f=e.target;if(!f.classList.contains('mf-row-form'))return;if(f.dataset.submitting==='yes'){e.preventDefault();return;}f.dataset.submitting='yes';const button=f.querySelector('button');button.disabled=true;button.textContent='Saving…';});
render(false);
})();
