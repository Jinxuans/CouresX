// 价格表（价格列表页、对接文档页、平台对接页共用）：服务端搜索 + 分页，商品上万时只渲染当前一页
// 用法：页面里 app.component('price-table', PriceTable)，模板写
//   <price-table :columns="cols"></price-table>
//   cols：[{ key, label, center?, width? }]，key 可选：
//     cid 对接ID、fenlei 分类ID、name 名称、content 说明（带上 content=1 请求）、price 我的价格、
//     levels 每个等级一列（取 adddjlist，按各商品的运算方式 * / + 换算，保留 2 位）
// 所有文本都用 Vue 文本插值输出，不用 v-html
(function () {
    const PAGE_SIZES = [50, 100, 200];
    const SEARCH_DELAY = 300;

    // 只注入一次样式
    if (!document.getElementById('price-table-style')) {
        const style = document.createElement('style');
        style.id = 'price-table-style';
        style.textContent =
            '.price-table .pt-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:8px}' +
            '.price-table .pt-search{max-width:320px}' +
            '.price-table .pt-wrap{overflow-x:auto}' +
            '.price-table .pt-wrap.pt-busy{opacity:.55}' +
            '.price-table .pt-tip{text-align:center;color:#999;padding:24px 8px !important}' +
            '.price-table .pt-err{color:#f56c6c}' +
            '.price-table .pt-pager{margin-top:10px;overflow-x:auto}';
        document.head.appendChild(style);
    }

    window.PriceTable = {
        props: {
            columns: { type: Array, required: true },
        },
        data() {
            return {
                rows: [],
                total: 0,
                page: 1,
                size: PAGE_SIZES[0],
                keyword: '', // 输入框内容
                query: '', // 当前结果对应的搜索词
                loaded: false, // 至少成功加载过一次
                loading: true,
                error: '',
                levels: [],
                levelsError: '',
                seq: 0, // 请求序号，丢弃过期响应
                timer: null,
                pageSizes: PAGE_SIZES,
            };
        },
        computed: {
            withContent() {
                return this.columns.some(c => c.key === 'content');
            },
            withLevels() {
                return this.columns.some(c => c.key === 'levels');
            },
            colCount() {
                return this.columns.reduce((n, c) => n + (c.key === 'levels' ? this.levels.length : 1), 0);
            },
        },
        mounted() {
            this.load();
            if (this.withLevels) {
                this.loadLevels();
            }
        },
        beforeUnmount() {
            clearTimeout(this.timer);
        },
        methods: {
            // 取当前页；返回的 Promise 不会 reject
            load() {
                const seq = ++this.seq;
                const keyword = this.keyword.trim();
                this.loading = true;
                this.error = '';
                const params = {
                    keyword: keyword,
                    offset: (this.page - 1) * this.size,
                    limit: this.size,
                };
                if (this.withContent) {
                    params.content = 1;
                }
                return axios.post('/apiadmin.php?act=getclass', params, {
                    emulateJSON: true
                }).then(r => {
                    if (seq !== this.seq) {
                        return;
                    }
                    this.loading = false;
                    if (!(r.data && r.data.code == 1 && Array.isArray(r.data.data))) {
                        this.error = (r.data && r.data.msg) ? String(r.data.msg) : '获取商品列表失败';
                        return;
                    }
                    const total = Number(r.data.total) || 0;
                    // 翻页期间有商品下架，当前页超出末尾：回到最后一页
                    if (!r.data.data.length && total > 0 && this.page > 1) {
                        this.page = Math.ceil(total / this.size);
                        this.load();
                        return;
                    }
                    this.rows = r.data.data;
                    this.total = total;
                    this.query = keyword;
                    this.loaded = true;
                }).catch(() => {
                    if (seq !== this.seq) {
                        return;
                    }
                    this.loading = false;
                    this.error = '获取商品列表失败，请检查网络后重试';
                });
            },
            loadLevels() {
                this.levelsError = '';
                return axios.post('/apiadmin.php?act=adddjlist', {
                    emulateJSON: true
                }).then(r => {
                    if (r.data && r.data.code == 1 && Array.isArray(r.data.data)) {
                        this.levels = r.data.data;
                    } else {
                        this.levelsError = (r.data && r.data.msg) ? String(r.data.msg) : '获取等级失败';
                    }
                }).catch(() => {
                    this.levelsError = '获取等级失败，请检查网络后重试';
                });
            },
            // 输入时稍等一下再搜，回车立即搜
            onInput() {
                clearTimeout(this.timer);
                this.timer = setTimeout(() => this.search(), SEARCH_DELAY);
            },
            search() {
                clearTimeout(this.timer);
                if (this.keyword.trim() === this.query && this.loaded && !this.error) {
                    return;
                }
                this.page = 1;
                this.load();
            },
            onPage(p) {
                this.page = p;
                this.load();
            },
            onSize(s) {
                this.size = s;
                this.page = 1;
                this.load();
            },
            retry() {
                this.load();
                if (this.withLevels && !this.levels.length) {
                    this.loadLevels();
                }
            },
            // 其他等级的价格：按该商品的运算方式换算（+ 为加，其余为乘）
            levelPrice(item, lv) {
                const base = Number(item.base);
                const rate = Number(lv.rate);
                return (item.yunsuan === '+' ? base + rate : base * rate).toFixed(2);
            },
        },
        template: '' +
            '<div class="price-table">' +
            '<div class="pt-bar">' +
            '<el-input class="pt-search" v-model="keyword" clearable placeholder="搜索平台名称 / ID" @input="onInput" @keyup.enter="search"></el-input>' +
            '<span v-if="levelsError" class="layui-font-12 pt-err">{{ levelsError }}</span>' +
            '</div>' +
            '<div class="pt-wrap" :class="{\'pt-busy\': loading && loaded}">' +
            '<table class="layui-table" lay-size="sm" style="width:max-content;min-width:100%;margin:0;">' +
            '<thead><tr>' +
            '<template v-for="c in columns" :key="c.key">' +
            '<template v-if="c.key === \'levels\'"><th v-for="(lv, i) in levels" :key="\'lv\' + i" class="center">{{ lv.rate }}</th></template>' +
            '<th v-else :class="{center: c.center}" :style="c.width ? {width: c.width} : null">{{ c.label }}</th>' +
            '</template>' +
            '</tr></thead>' +
            '<tbody>' +
            '<tr v-if="error"><td class="pt-tip pt-err" :colspan="colCount || columns.length">{{ error }} <a href="javascript:;" @click="retry">重试</a></td></tr>' +
            '<tr v-else-if="loading && !loaded"><td class="pt-tip" :colspan="colCount || columns.length">加载中...</td></tr>' +
            '<tr v-else-if="!rows.length"><td class="pt-tip" :colspan="colCount || columns.length">{{ query ? \'没有找到符合条件的商品\' : \'暂无商品\' }}</td></tr>' +
            '<template v-else>' +
            '<tr v-for="item in rows" :key="item.cid">' +
            '<template v-for="c in columns" :key="c.key">' +
            '<template v-if="c.key === \'levels\'"><td v-for="(lv, i) in levels" :key="\'lv\' + i" class="center">{{ levelPrice(item, lv) }}</td></template>' +
            '<td v-else-if="c.key === \'content\'" style="white-space:pre-wrap;">{{ item.content }}</td>' +
            '<td v-else :class="{center: c.center}">{{ item[c.key] }}</td>' +
            '</template>' +
            '</tr>' +
            '</template>' +
            '</tbody>' +
            '</table>' +
            '</div>' +
            '<div class="pt-pager" v-if="total > 0">' +
            '<el-pagination background small layout="total, sizes, prev, pager, next, jumper" :total="total" :page-size="size" :current-page="page" :page-sizes="pageSizes" :pager-count="5" :disabled="loading" @current-change="onPage" @size-change="onSize"></el-pagination>' +
            '</div>' +
            '</div>',
    };
})();
