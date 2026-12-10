// Combobox pesquisável. O select original continua sendo a fonte do código selecionado.
export const normalizarBusca=s=>String(s??'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('pt-BR').trim();
export function filtrarOpcoes(opcoes,texto){
  const termos=normalizarBusca(texto).split(/\s+/).filter(Boolean);
  return opcoes.filter(o=>termos.every(t=>normalizarBusca(o.text).includes(t)));
}
export function montarCombo(select){
  const id=select.id, label=document.querySelector('label[for="'+id+'"]');
  const wrap=document.createElement('div');wrap.className='dt-combo';
  const input=document.createElement('input');input.type='text';input.id=id+'Busca';input.autocomplete='off';input.spellcheck=false;
  input.placeholder='Digite para buscar';input.setAttribute('role','combobox');input.setAttribute('aria-autocomplete','list');input.setAttribute('aria-expanded','false');input.setAttribute('aria-controls',id+'Opcoes');
  if(label){label.htmlFor=input.id;}else input.setAttribute('aria-label','Buscar opção');
  const toggle=document.createElement('button');toggle.type='button';toggle.className='dt-combo-toggle';toggle.textContent='⌄';toggle.setAttribute('aria-label','Mostrar opções');toggle.tabIndex=-1;
  const list=document.createElement('div');list.id=id+'Opcoes';list.className='dt-combo-list';list.setAttribute('role','listbox');list.hidden=true;
  if(label){if(!label.id)label.id=id+'Rotulo';list.setAttribute('aria-labelledby',label.id);}
  select.after(wrap);wrap.append(input,toggle,list);select.hidden=true;
  let items=[],active=-1,open=false;
  const options=()=>Array.from(select.options).filter(o=>!o.disabled&&!o.hidden);
  const selected=()=>select.selectedOptions[0]?.text??'';
  function sync(){
    close();input.value=selected();input.disabled=select.disabled;toggle.disabled=select.disabled;
  }
  function highlight(i){
    active=i;Array.from(list.children).forEach((n,j)=>n.classList.toggle('active',i===j));
    if(i>=0&&items[i]){input.setAttribute('aria-activedescendant',id+'Opt'+i);list.children[i]?.scrollIntoView({block:'nearest'});}
    else input.removeAttribute('aria-activedescendant');
  }
  function draw(query){
    items=filtrarOpcoes(options(),query);list.replaceChildren();active=-1;input.removeAttribute('aria-activedescendant');
    if(!items.length){const empty=document.createElement('div');empty.className='dt-combo-empty';empty.textContent='Sem resultados';list.append(empty);return;}
    items.forEach((o,i)=>{const row=document.createElement('div');row.id=id+'Opt'+i;row.className='dt-combo-option';row.setAttribute('role','option');row.setAttribute('aria-selected',String(o.value===select.value));row.textContent=o.text;
      row.addEventListener('mousedown',e=>e.preventDefault());row.addEventListener('click',()=>choose(i));list.append(row);});
  }
  function show(query=''){open=true;list.hidden=false;input.setAttribute('aria-expanded','true');draw(query);}
  function abrirBusca(){input.value='';show('');}
  function close(){open=false;list.hidden=true;input.setAttribute('aria-expanded','false');input.removeAttribute('aria-activedescendant');active=-1;}
  function choose(i){const o=items[i];if(!o)return;const changed=select.value!==o.value;select.value=o.value;sync();if(changed)select.dispatchEvent(new Event('change',{bubbles:true}));}
  input.addEventListener('focus',()=>{if(!open)abrirBusca();});
  input.addEventListener('click',()=>{if(!open)abrirBusca();});
  input.addEventListener('input',()=>show(input.value));
  input.addEventListener('keydown',e=>{
    if(e.key==='ArrowDown'||e.key==='ArrowUp'){e.preventDefault();if(!open)abrirBusca();if(items.length)highlight(active<0?(e.key==='ArrowDown'?0:items.length-1):(active+(e.key==='ArrowDown'?1:-1)+items.length)%items.length);}
    else if(e.key==='Enter'&&open){e.preventDefault();if(active>=0)choose(active);else if(input.value.trim()&&items.length===1)choose(0);}
    else if(e.key==='Escape'&&open){e.preventDefault();sync();}
    else if(e.key==='Tab')sync();
  });
  toggle.addEventListener('mousedown',e=>e.preventDefault());
  toggle.addEventListener('click',()=>{if(open)sync();else{input.focus();abrirBusca();}});
  wrap.addEventListener('focusout',e=>{if(!wrap.contains(e.relatedTarget))setTimeout(()=>{if(!wrap.contains(document.activeElement))sync();},150);});
  document.addEventListener('pointerdown',e=>{if(open&&!wrap.contains(e.target))sync();});
  select.addEventListener('change',sync);
  sync();return {sync};
}
