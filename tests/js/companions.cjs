const {test} = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require('node:path').join(__dirname,'../../resources/assets/companions.js'),'utf8');
function fixture(maximum=3) {
    const handlers={}; const toggle={checked:false,addEventListener:(name,callback)=>{handlers[name]=callback;}};
    const holder={hidden:false,items:[],querySelectorAll:()=>holder.items,appendChild:row=>holder.items.push(row)};
    function row(index) {
        const inputs=['first_name','last_name','phone'].map(field=>({name:`guests[${index}][${field}]`,attrs:{id:`rsvp-guest-${index}-${field}`},getAttribute(key){return this.attrs[key]||null;},setAttribute(key,value){this.attrs[key]=value;},focus(){this.focused=true;}}));
        const labels=inputs.map(input=>({attrs:{for:input.attrs.id},getAttribute(key){return this.attrs[key]||null;},setAttribute(key,value){this.attrs[key]=value;}}));
        const entry={inputs,labels,add:{},removeButton:{},remove(){holder.items=holder.items.filter(item=>item!==entry);},querySelectorAll:selector=>selector==='input'?inputs:[...inputs,...labels],querySelector:selector=>selector==='input'?inputs[0]:selector==='[data-guest-add]'?entry.add:entry.removeButton};
        entry.removeButton.closest=()=>entry; return entry;
    }
    holder.items=[row(0)];
    const form={dataset:{maximum:String(maximum)},querySelector:selector=>selector==='[data-guest-switch]'?toggle:selector==='[data-guest-rows]'?holder:{content:{cloneNode:()=>row('__INDEX__')}},addEventListener:(name,callback)=>{handlers[name]=callback;}};
    vm.runInNewContext(source,{document:{querySelector:()=>form}});
    const click=(kind,targetRow=holder.items[0])=>handlers.click({target:{closest:selector=>selector===`[data-guest-${kind}]`?(kind==='add'?targetRow.add:targetRow.removeButton):null}});
    return {toggle,holder,handlers,click};
}
test('switch controls required fields and protects the first companion row',()=>{
    const f=fixture(); assert.equal(f.holder.hidden,true); assert.equal(f.holder.items[0].inputs[0].disabled,true);
    f.toggle.checked=true; f.handlers.change();
    assert.equal(f.holder.hidden,false); assert.equal(f.holder.items[0].inputs[0].required,true);
    f.click('remove'); assert.equal(f.holder.items.length,1); assert.equal(f.holder.items[0].removeButton.hidden,true);
    f.toggle.checked=false; f.handlers.change(); assert.equal(f.holder.items[0].inputs[0].required,false);
});
test('adding stops at the maximum and removing renumbers names and label targets',()=>{
    const f=fixture(); f.toggle.checked=true; f.handlers.change();
    f.click('add'); f.click('add'); f.click('add'); assert.equal(f.holder.items.length,3);
    assert.equal(f.holder.items[0].add.disabled,true);
    f.click('remove',f.holder.items[1]); assert.equal(f.holder.items.length,2);
    assert.equal(f.holder.items[1].inputs[0].name,'guests[1][first_name]');
    assert.equal(f.holder.items[1].labels[0].attrs.for,'rsvp-guest-1-first_name');
    assert.equal(f.holder.items[1].removeButton.hidden,false); assert.equal(f.holder.items[0].add.disabled,false);
});
test('a zero allowance cannot enable or add companion rows',()=>{
    const f=fixture(0); f.toggle.checked=true; f.handlers.change(); f.click('add');
    assert.equal(f.holder.items.length,1); assert.equal(f.holder.hidden,true); assert.equal(f.holder.items[0].inputs[0].disabled,true);
});
