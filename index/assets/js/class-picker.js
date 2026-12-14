// 平台（商品）下拉框：服务端搜索 + 分页。商品上万时不能一次全部拉到浏览器，下拉框先放一页，滚到底部附近自动加载下一页
// 用法：Vue 选项里加 mixins: [classPicker({ fenlei: vm => vm.fid })]
//   el-select 加 filterable remote :remote-method="searchClass" :loading="classLoading"，选项循环 classOptions，
//   末尾放 <el-option v-if="classMoreText" v-class-more="onClassMore" class="class-more" disabled :value="-1" :label="classMoreText"></el-option>
// opts.fenlei(vm)：返回当前分类 id，空为全部；不传则不按分类筛选
(function () {
    const PAGE_SIZE = 50;
    // 距离列表底部还有这么多像素时就开始加载下一页
    const PRELOAD_PX = 160;

    // 末尾那条提示进入（或离开）下拉框可视区域时回调 binding.value(是否可见)
    // 下拉框是滚动容器 .el-scrollbar__wrap；收起时下拉框 display:none，提示不可见，不会触发
    function observeMore(el, binding) {
        el.__classMoreCb = binding.value;
        const root = el.closest('.el-scrollbar__wrap');
        // 提示文字（已加载条数、加载中、失败）变了才重新观察：重新观察会立即回调一次当前状态，
        // 这样加载完一页后提示仍在可视区域（列表不够长）会接着加载
        const key = el.textContent + '|' + (root ? 1 : 0);
        if (el.__classMoreIO && el.__classMoreKey === key) {
            return;
        }
        if (el.__classMoreIO) {
            el.__classMoreIO.disconnect();
        }
        el.__classMoreKey = key;
        el.__classMoreIO = new IntersectionObserver(entries => {
            const entry = entries[entries.length - 1];
            if (typeof el.__classMoreCb === 'function') {
                el.__classMoreCb(entry.isIntersecting);
            }
        }, { root: root, rootMargin: '0px 0px ' + PRELOAD_PX + 'px 0px' });
        el.__classMoreIO.observe(el);
    }

    const classMoreDirective = {
        mounted: observeMore,
        updated: observeMore,
        unmounted(el) {
            if (el.__classMoreIO) {
                el.__classMoreIO.disconnect();
                el.__classMoreIO = null;
            }
        },
    };

    window.classPicker = function (opts) {
        opts = opts || {};
        return {
            directives: {
                classMore: classMoreDirective,
            },
            data() {
                return {
                    class1: [], // 已加载的搜索结果
                    classTotal: 0, // 符合条件的商品总数
                    classLoading: false, // 新搜索加载中（el-select 会换成"加载中"）
                    classMoreLoading: false, // 下一页加载中
                    classMoreFailed: false, // 下一页加载失败；提示滚出可视区域后再滚回来时重试
                    classQuery: { id: '', keyword: '' }, // 当前结果对应的搜索条件，加载下一页沿用
                    classOffset: 0, // 下一页从服务端第几条开始（去重后 class1 可能比它短）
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
                // 列表末尾的提示；全部加载完为空（提示随之移除）
                classMoreText() {
                    if (this.classOffset >= this.classTotal) {
                        return '';
                    }
                    if (this.classMoreLoading) {
                        return '加载中…';
                    }
                    if (this.classMoreFailed) {
                        return '加载失败，上滑后再下滑重试';
                    }
                    return '下滑加载更多（' + this.classOffset + '/' + this.classTotal + '）';
                },
            },
            methods: {
                // 按关键词搜索商品；返回的 Promise 不会 reject
                searchClass(keyword) {
                    const seq = ++this.classSeq;
                    const fenlei = opts.fenlei ? opts.fenlei(this) : '';
                    const query = {
                        id: fenlei === undefined || fenlei === null ? '' : fenlei,
                        keyword: String(keyword || '').trim(),
                    };
                    this.classLoading = true;
                    this.classMoreLoading = false;
                    this.classMoreFailed = false;
                    return axios.post('/apiadmin.php?act=getclass', {
                        id: query.id,
                        keyword: query.keyword,
                        limit: PAGE_SIZE,
                    }, {
                        emulateJSON: true
                    }).then(r => {
                        if (seq !== this.classSeq) {
                            return;
                        }
                        this.classLoading = false;
                        if (r.data && r.data.code == 1) {
                            this.classQuery = query;
                            this.class1 = Array.isArray(r.data.data) ? r.data.data : [];
                            this.classOffset = this.class1.length;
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
                // 列表末尾提示进入可视区域：加载下一页，沿用当前搜索条件
                onClassMore(visible) {
                    if (!visible) {
                        this.classMoreFailed = false;
                        return;
                    }
                    if (this.classLoading || this.classMoreLoading || this.classMoreFailed || this.classOffset >= this.classTotal) {
                        return;
                    }
                    const seq = this.classSeq; // 期间有新搜索就丢弃这一页
                    this.classMoreLoading = true;
                    axios.post('/apiadmin.php?act=getclass', {
                        id: this.classQuery.id,
                        keyword: this.classQuery.keyword,
                        offset: this.classOffset,
                        limit: PAGE_SIZE,
                    }, {
                        emulateJSON: true
                    }).then(r => {
                        if (seq !== this.classSeq) {
                            return;
                        }
                        this.classMoreLoading = false;
                        if (!(r.data && r.data.code == 1)) {
                            this.classMoreFailed = true;
                            return;
                        }
                        const rows = Array.isArray(r.data.data) ? r.data.data : [];
                        // 两次请求之间有商品上架，后面的会往后挪，去掉已经有的
                        const seen = new Set(this.class1.map(c => String(c.cid)));
                        this.class1 = this.class1.concat(rows.filter(c => !seen.has(String(c.cid))));
                        this.classOffset += rows.length;
                        // 两次请求之间有商品下架，可能取不到剩下的，以实际为准，免得一直提示加载更多
                        this.classTotal = rows.length ? (Number(r.data.total) || this.classOffset) : this.classOffset;
                    }).catch(() => {
                        if (seq === this.classSeq) {
                            this.classMoreLoading = false;
                            this.classMoreFailed = true;
                        }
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
})();
