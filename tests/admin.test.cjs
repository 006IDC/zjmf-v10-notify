const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm');
const root=process.env.SIX_PACKAGE_ROOT||__dirname+'/../public/plugins/addon/six_notify';
const source=fs.readFileSync(root+'/template/admin/js/six_notify.js','utf8');
function mount(){
  let instance;
  function Vue(o){
    Object.assign(this,o.data()); this.$mount=()=>{instance=this;};
    Object.defineProperty(this,'templatePreview',{get:o.computed.templatePreview.bind(this)});
    for(const [k,fn] of Object.entries(o.methods))this[k]=fn.bind(this);
  }
  const window={};
  vm.runInNewContext(source,{window,Vue,comConfig:{},comPagination:{},document:{getElementById:()=>({})},URLSearchParams});
  window.onload();return instance;
}

test('重发限有权限的当前行，重复点击合并，翻页失效',async()=>{
 const v=mount(),row={id:1,can_retry:true}; let n=0;
 v.canRetry=true;v.canLogs=true;v.logs=[row];v.$message={success:()=>{}};
 v.request=async path=>{if(path==='retry'){n++;return {};}return {list:[],count:0};};
 v.retryTarget={...row};await v.retry();assert.equal(n,0);
 v.retryTarget=row;v.canRetry=false;await v.retry();assert.equal(n,0);
 v.canRetry=true;await Promise.all([v.retry(),v.retry()]);assert.equal(n,1);
 v.filters.page=3;v.filters.status='failed';await v.loadLogs();assert.equal(v.filters.page,1);
 await v.resetLogs();assert.equal(v.filters.status,'');assert.equal(v.retryTarget,null);
});
test('支付模板编辑可定位变量，预览用示例，试发不改已保存模板',async()=>{
 const v=mount(),calls=[];
 v.canManage=true;v.canLogs=false;v.$message={success(){}};
 v.request=async(path,data)=>{calls.push([path,data]);return {};};
 const row={key:'order_pay',template:'付款 ',variables:{payment_method:'余额支付'}};
 v.openTemplate(row);
 assert.equal(v.variableNames.payment_method,'支付方式');
 v.insertVariable('payment_method');assert.equal(v.templateText,'付款 {payment_method}');
 assert.equal(v.templatePreview,'付款 余额支付');
 v.templateTestChannel=3; await v.testTemplate();
 assert.equal(row.template,'付款 ');assert.equal(calls[0][0],'test');
 assert.equal(calls[0][1].template,'付款 {payment_method}');
});
