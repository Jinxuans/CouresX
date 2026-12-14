// 平台（商品）下拉框：服务端搜索 + 分页。商品上万时不能一次全部拉到浏览器，下拉框只放当前搜索结果
// 用法：Vue 选项里加 mixins: [classPicker({ fenlei: vm => vm.fid })]
//   el-select 加 filterable remote :remote-method="searchClass" :loading="classLoading"，选项循环 classOptions，
//   末尾放 <el-option v-if="classMoreText" disabled :value="-1" :label="classMoreText"></el-option>
// opts.fenlei(vm)：返回当前分类 id，空为全部；不传则不按分类筛选
window.classPicker = function (opts) {
    opts = opts || {};
    const PAGE_SIZE = 50;
    return {
        data() {
            return {
                class1: [], // 当前搜索结果
                classTotal: 0, // 符合条件的商品总数
                classLoading: false,
                classPicked: null, // 已选商品；选中后换成详情（含说明）
                classSeq: 0, // 搜索请求序号，丢弃过期响应
                classInfoSeq: 0, // 详情请求序号
            };
        },
        computed: {
            // 已选商品不在当前搜索结果里时也保留在选项中，否则下拉框只显示 cid
            classOptions() {
                const picked = this.classPicked;
                if (picked && !this.class1.some(c => c.cid == picked.cid)) {
                    return [picked].concat(this.class1);
                }
                return this.class1;
            },
            classMoreText() {
                return this.classTotal > this.class1.length
                    ? '共 ' + this.classTotal + ' 个，仅显示前 ' + this.class1.length + ' 个，请输入名称或 ID 搜索'
                    : '';
            },
        },
        methods: {
            // 按关键词搜索商品；返回的 Promise 不会 reject
            searchClass(keyword) {
                const seq = ++this.classSeq;
                const fenlei = opts.fenlei ? opts.fenlei(this) : '';
                this.classLoading = true;
                return axios.post('/apiadmin.php?act=getclass', {
                    id: fenlei === undefined || fenlei === null ? '' : fenlei,
                    keyword: String(keyword || '').trim(),
                    limit: PAGE_SIZE,
                }, {
                    emulateJSON: true
                }).then(r => {
                    if (seq !== this.classSeq) {
                        return;
                    }
                    this.classLoading = false;
                    if (r.data && r.data.code == 1) {
                        this.class1 = Array.isArray(r.data.data) ? r.data.data : [];
                        this.classTotal = Number(r.data.total) || this.class1.length;
                    } else {
                        layer.msg(r.data && r.data.msg ? r.data.msg : '获取平台列表失败', { icon: 2 });
                    }
                }).catch(() => {
                    if (seq !== this.classSeq) {
                        return;
                    }
                    this.classLoading = false;
                    layer.msg('获取平台列表失败，请重试', { icon: 2 });
                });
            },
            // 只记下选中项（不取详情），用于只需要显示名称的下拉框
            rememberClass(cid) {
                this.classPicked = cid ? (this.classOptions.find(c => c.cid == cid) || null) : null;
                return this.classPicked;
            },
            // 选中商品：记下选中项并取详情；返回详情，取不到或已被更新的选择取代时返回 null
            pickClass(cid) {
                this.rememberClass(cid);
                const seq = ++this.classInfoSeq;
                if (!cid) {
                    return Promise.resolve(null);
                }
                return axios.post('/apiadmin.php?act=getclassinfo', {
                    cid: cid
                }, {
                    emulateJSON: true
                }).then(r => {
                    if (seq !== this.classInfoSeq) {
                        return null;
                    }
                    if (r.data && r.data.code == 1 && r.data.data) {
                        this.classPicked = r.data.data;
                        return r.data.data;
                    }
                    layer.msg(r.data && r.data.msg ? r.data.msg : '获取商品详情失败', { icon: 2 });
                    return null;
                }).catch(() => {
                    if (seq === this.classInfoSeq) {
                        layer.msg('获取商品详情失败，请重试', { icon: 2 });
                    }
                    return null;
                });
            },
            // 分类换了：已选商品不属于新分类时返回 true（由页面清空选择）
            classOutOfFenlei(fenlei) {
                const picked = this.classPicked;
                return !!picked && fenlei !== '' && fenlei !== undefined && fenlei !== null && picked.fenlei != fenlei;
            },
        },
    };
};
