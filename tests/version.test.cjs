const vm=require('node:vm'),fs=require('node:fs'),assert=require('node:assert/strict');
const dir=process.env.SIX_PACKAGE_ROOT || __dirname+'/../public/plugins/addon/six_notify';
function mount(file){
 let app;
 const ctx={window:{location:{pathname:'/admin/plugin/1/index.htm'}},comConfig:{},comPagination:{},document:{getElementById(){}},URLSearchParams,
  Vue:function(o){app=Object.assign(this,o.data(),o.methods,{$mount(){},$message:{error(e){throw Error(e)},warning(e){throw Error(e)},success(){}},$set(obj,k,v){obj[k]=v}})}};
 vm.runInNewContext(fs.readFileSync(dir+'/'+file,'utf8'),ctx);
 ctx.window.onload();app.canManage=true;return app;
}
(async()=>{
 const v=mount('template/admin/js/six_notify.js');
 const channel={id:2,kind:'webhook',name:'ops',enabled:0,edit_version:'r1'};
 const event={key:'order_pay',channel_ids:[2],channels_version:'c1',template_version:'t1',available:true,template:'test'};
 const posts=[];v.request=async(p,d)=>{if(p==='setup')return {channels:[channel],events:[event]};posts.push([p,d]);return {edit_version:'c2'}};
 v.channelFields=[];v.openChannel(channel);v.channelForm.name='new';await v.saveChannel();
 await v.saveRule(event);await v.saveRule(event);
 v.openTemplate(event);v.templateText='new';await v.saveTemplate();
 v.confirmRemove(channel);await v.removeChannel();
 assert.deepEqual(posts.map(([p,d])=>[p,d.edit_version]),[['channel','r1'],['rule','c1'],['rule','c2'],['template','t1'],['remove','r1']]);
 assert.equal(posts[0][1].enabled,0);console.log('CHECK notify_form PASS');
})().catch(e=>{console.error(e);process.exitCode=1});
