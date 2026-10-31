const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../resources/assets/guest.js'),'utf8');
function fixture() {
    let now=1000; let confirmations=0; const tasks=[]; let submit;
    const button={disabled:false};
    const form={dataset:{rsvpConfirm:'Confirm?',rsvpCancelUntil:'3000'},querySelector:()=>button,addEventListener:(name,callback)=>{submit=callback;}};
    const document={querySelector:()=>null,querySelectorAll:()=>[form]};
    const window={confirm:()=>{confirmations++;return true;},setTimeout:callback=>tasks.push(callback)};
    vm.runInNewContext(source,{document,window,Date:{now:()=>now}});
    return {button,tasks,setNow:value=>{now=value;},submit:event=>submit(event),confirmations:()=>confirmations};
}
test('withdrawal button becomes disabled at the cutoff without a page reload',()=>{
    const f=fixture(); assert.equal(f.button.disabled,false);
    f.setNow(3000); f.tasks[0](); assert.equal(f.button.disabled,true);
});
test('expired submission is stopped before showing a confirmation dialog',()=>{
    const f=fixture(); f.setNow(3001); let prevented=false;
    f.submit({preventDefault(){prevented=true;}});
    assert.equal(prevented,true); assert.equal(f.button.disabled,true); assert.equal(f.confirmations(),0);
});
