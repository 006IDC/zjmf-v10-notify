(function (window) {
  const previousOnload = window.onload;
  window.onload = function () {
    const mount = document.getElementById('content');
    const columns = (...pairs) => pairs.map(([colKey, title, width]) => ({ colKey, title, width }));
    new Vue({
      components: { comConfig, comPagination },
      data() {
        return {
          tab: 'channels',
          loading: false,
          logsLoading: false,
          saving: false,
          channels: [],
          events: [],
          logs: [],
          logCount: 0,
          logRequest: 0, retryTarget: null, retryBusy: false,
          channelVisible: false,
          templateVisible: false,
          removeVisible: false,
          removeTarget: null,
          detailVisible: false,
          detail: {},
          dingtalkMode: 'app',
          configuredFields: [],
          templateTestChannel: null,
          channelForm: { id: 0, name: '', kind: 'wecom', enabled: true, config: {} },
          templateEvent: { key: '', label: '', variables: {}, default_template: '' },
          variableNames: {
            site: '站点名称', event: '通知事件', time: '发生时间', order_id: '订单编号',
            amount: '订单金额', client_id: '客户编号', client_name: '客户名称',
            order_type: '订单类型', product_name: '商品名称', payment_method: '支付方式',
            ticket_num: '工单编号', ticket_title: '工单标题', host_id: '产品编号',
            wait_handle_host_num: '待处理数量',
          },
          templateText: '',
          filters: { page: 1, limit: 20, event: '', channel_id: '', status: '' },
          statuses: [
            { value: 'queued', label: '待发送' },
            { value: 'sending', label: '发送中' },
            { value: 'sent', label: '已接受' },
            { value: 'retry', label: '等待重试' },
            { value: 'unknown', label: '结果待核' },
            { value: 'failed', label: '发送失败' },
            { value: 'cancelled', label: '已取消' },
          ],
          kinds: [
            { value: 'wecom', label: '企业微信群机器人' },
            { value: 'feishu', label: '飞书群机器人' },
            { value: 'telegram', label: 'Telegram Bot' },
            { value: 'dingtalk', label: '钉钉机器人' },
            { value: 'webhook', label: '自定义 Webhook' },
          ],
          channelColumns: columns(
            ['name', '名称', 220],
            ['kind', '渠道类型', 180],
            ['enabled', '状态', 100],
            ['op', '操作', 220],
          ),
          ruleColumns: columns(
            ['group', '分类', 120],
            ['label', '通知事件', 220],
            ['targets', '接收渠道'],
          ),
          templateColumns: columns(
            ['group', '分类', 120],
            ['label', '通知事件', 280],
            ['op', '操作', 180],
          ),
          logColumns: columns(
            ['time', '提交时间', 180],
            ['label', '通知事件', 190],
            ['channel_name', '接收渠道', 150],
            ['status', '状态', 110],
            ['attempts', '尝试次数', 90],
            ['message', '结果', 280],
            ['op', '操作', 150],
          ),
        };
      },
      computed: {
        canManage() {
          return this.$checkPermission('auth_six_notify_manage');
        },
        canLogs() {
          return this.$checkPermission('auth_six_notify_logs');
        },
        canRetry() {
          return this.$checkPermission('auth_six_notify_retry');
        },
        enabledChannels() {
          return this.channels.filter((item) => !!item.enabled);
        },
        channelFields() {
          const standard = {
            url: { label: 'Webhook 地址', secret: true },
            secret: { label: '签名密钥', secret: true },
            token: { label: 'Bot Token', secret: true },
            chat_id: { label: 'Chat ID' },
            app_key: { label: 'App Key' },
            app_secret: { label: 'App Secret', secret: true },
            conversation_id: { label: '群会话 ID' },
            robot_code: { label: '机器人编码' },
          };
          const byKind = {
            wecom: ['url'],
            feishu: ['url', 'secret'],
            telegram: ['token', 'chat_id'],
            dingtalk: ['app_key', 'app_secret', 'conversation_id', 'url', 'secret'],
            webhook: ['url', 'secret'],
          };
          const names =
            this.channelForm.kind === 'dingtalk'
              ? this.dingtalkMode === 'legacy'
                ? ['url', 'secret']
                : ['app_key', 'app_secret', 'conversation_id', 'robot_code']
              : byKind[this.channelForm.kind] || [];
          return names.map((name) => ({ name, ...standard[name] }));
        },
        configuredLabels() {
          return this.channelFields
            .filter((field) => this.configuredFields.includes(field.name))
            .map((field) => field.label)
            .join('、');
        },
        templatePreview() {
          return this.templateText.replace(/\{([a-z][a-z0-9_]*)\}/gi, (all, key) =>
            Object.prototype.hasOwnProperty.call(this.templateEvent.variables || {}, key)
              ? String(this.templateEvent.variables[key])
              : all,
          );
        },
      },
      methods: {
        async request(path, payload) {
          const result =
            payload === undefined
              ? await Axios.get('/six_notify/' + path)
              : await Axios.post('/six_notify/' + path, payload);
          const body = result.data || {};
          if (Number(body.status) !== 200) throw new Error(body.msg || '操作失败');
          return body.data || {};
        },
        showError(error) {
          this.$message.error(error && error.message ? error.message : '操作失败');
        },
        kindLabel(kind) {
          const item = this.kinds.find((item) => item.value === kind);
          return item ? item.label : kind;
        },
        closeChannel() {
          this.channelVisible = false;
          this.channelForm.config = {};
        },
        async loadSetup() {
          this.loading = true;
          try {
            const data = await this.request('setup');
            this.channels = data.channels || [];
            this.events = data.events || [];
          } catch (error) {
            this.showError(error);
          } finally {
            this.loading = false;
          }
        },
        changeTab(value) {
          if (value === 'logs' && this.canLogs) this.loadLogs();
        },
        openChannel(row) {
          const source = row || { id: 0, name: '', kind: 'wecom', enabled: 1 };
          this.channelForm = {
            id: source.id || 0, edit_version: source.edit_version,
            name: source.name || '',
            kind: source.kind || 'wecom',
            enabled: !!source.enabled,
            config: {},
          };
          this.configuredFields = Array.isArray(source.fields) ? source.fields.slice() : [];
          this.dingtalkMode = this.configuredFields.includes('url') ? 'legacy' : 'app';
          this.channelVisible = true;
        },
        async saveChannel(event) {
          if (event && event.e && event.e.preventDefault) event.e.preventDefault();
          if (!this.canManage || this.saving) return;
          const form = this.channelForm;
          if (!form.name || !form.kind) return this.$message.warning('请填写名称和渠道类型');
          const config = {};
          this.channelFields.forEach((field) => {
            if (form.config[field.name]) config[field.name] = form.config[field.name];
          });
          if (
            !form.id &&
            (((form.kind === 'wecom' || form.kind === 'feishu' || form.kind === 'webhook') &&
              !config.url) ||
              (form.kind === 'telegram' && (!config.token || !config.chat_id)) ||
              (form.kind === 'dingtalk' &&
                (this.dingtalkMode === 'legacy'
                  ? !config.url
                  : !config.app_key ||
                    !config.app_secret ||
                    !config.conversation_id ||
                    !config.robot_code)))
          )
            return this.$message.warning('请填写当前渠道的连接信息');
          this.saving = true;
          try {
            await this.request('channel', {
              id: form.id, edit_version: form.edit_version,
              name: form.name,
              kind: form.kind,
              enabled: form.enabled ? 1 : 0,
              config,
            });
            this.closeChannel();
            this.$message.success('保存成功');
            await this.loadSetup();
          } catch (error) {
            this.showError(error);
          } finally {
            this.saving = false;
          }
        },
        confirmRemove(row) {
          if (!this.canManage) return;
          this.removeTarget = row;
          this.removeVisible = true;
        },
        async removeChannel() {
          if (!this.canManage || !this.removeTarget) return;
          this.saving = true;
          try {
            await this.request('remove', { id: this.removeTarget.id, edit_version: this.removeTarget.edit_version });
            this.removeVisible = false;
            this.removeTarget = null;
            this.$message.success('删除成功');
            await this.loadSetup();
          } catch (error) {
            this.showError(error);
          } finally {
            this.saving = false;
          }
        },
        async testChannel(row) {
          if (!this.canManage) return;
          try {
            await this.request('test', { id: row.id });
            this.$message.success('测试任务已提交，请到接收端核对');
            if (this.canLogs) this.loadLogs();
          } catch (error) {
            this.showError(error);
          }
        },
        async saveRule(row) {
          if (!this.canManage || !row.available || row.pending) return;
          this.$set(row, 'pending', true);
          try {
            const saved = await this.request('rule', { event: row.key, channel_ids: row.channel_ids || [], edit_version: row.channels_version });
            row.channels_version = saved.edit_version;
            this.$message.success('规则已保存');
          } catch (error) {
            this.showError(error);
            await this.loadSetup();
          } finally {
            this.$set(row, 'pending', false);
          }
        },
        openTemplate(row) {
          this.templateEvent = row;
          this.templateText = row.template || row.default_template || '';
          this.templateTestChannel = null;
          this.templateVisible = true;
        },
        insertVariable(key) {
          this.templateText += '{' + key + '}';
        },
        async saveTemplate() {
          if (!this.canManage) return;
          this.saving = true;
          try {
            await this.request('template', {
              edit_version: this.templateEvent.template_version,
              event: this.templateEvent.key,
              template: this.templateText,
            });
            this.templateVisible = false;
            this.$message.success('模板已保存');
            await this.loadSetup();
          } catch (error) {
            this.showError(error);
          } finally {
            this.saving = false;
          }
        },
        async testTemplate() {
          if (!this.canManage || !this.templateTestChannel) return;
          this.saving = true;
          try {
            await this.request('test', {
              id: this.templateTestChannel,
              event: this.templateEvent.key,
              template: this.templateText,
            });
            this.$message.success('测试任务已提交，请到接收端核对');
          } catch (error) {
            this.showError(error);
          } finally {
            this.saving = false;
          }
        },
        resetLogs(){
          Object.assign(this.filters,{event:'', channel_id:'', status:'', page:1});
          return this.loadLogs();
        },
        searchLogs() {
          this.filters.page = 1;
          this.loadLogs();
        },
        pageLogs(page) {
          this.filters.page = typeof page === 'number' ? page : page.current;
          if (page.pageSize) this.filters.limit = page.pageSize;
          this.loadLogs();
        },
        async loadLogs() {
          if (!this.canLogs) return;
          this.logsLoading = true;
          this.logs=[];
          this.logCount=0;
          this.retryTarget=null;
          const request = ++this.logRequest;
          try {
            const query = new URLSearchParams(
              Object.fromEntries(
                Object.entries(this.filters).filter(([, value]) => value !== '' && value != null),
              ),
            ).toString();
            const data = await this.request('logs?' + query);
            if (request === this.logRequest) {
              const last=Math.max(1,Math.ceil(Number(data.count||0)/this.filters.limit));
              if(this.filters.page>last){this.filters.page=last;return this.loadLogs();}
              this.logs = data.list || [];
              this.logCount = Number(data.count || 0);
            }
          } catch (error) {
            if (request === this.logRequest) this.showError(error);
          } finally {
            if (request === this.logRequest) this.logsLoading = false;
          }
        },
        async retry() {
          const row=this.retryTarget;
          if(this.retryBusy || !this.canRetry || !row?.can_retry || !this.logs.includes(row))return;
          this.retryBusy=true;
          this.retryTarget=null;
          try {
            await this.request('retry', { id: row.id });
            this.$message.success('已提交重发');
            await this.loadLogs();
          } catch (error) {
            this.showError(error);
          } finally {
            this.retryBusy=false;
          }
        },
        statusLabel(status) {
          const item = this.statuses.find((item) => item.value === status);
          return item ? item.label : status;
        },
        statusTheme(status) {
          return (
            {
              sent: 'success',
              failed: 'danger',
              retry: 'warning',
              unknown: 'warning',
              queued: 'primary',
              cancelled: 'default',
            }[status] || 'default'
          );
        },
        formatTime(value) {
          return value ? new Date(Number(value) * 1000).toLocaleString('zh-CN', { hour12: false }) : '--';
        },
      },
      mounted() {
        this.loadSetup();
      },
    }).$mount(mount);
    if (typeof previousOnload === 'function') previousOnload();
  };
})(window);
