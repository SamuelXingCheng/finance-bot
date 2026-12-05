// web/app.js — 個人資產管理前端（不需打包，直接上傳即可）
// 依賴：Vue 3、Chart.js、chartjs-plugin-datalabels（由 index.html 從 CDN 載入）
(function () {
'use strict';
const { createApp, ref, computed, nextTick, onMounted, onUnmounted } = Vue;
Chart.register(ChartDataLabels);

// ===== API 工具 =====
// 個人登入：token 存在 localStorage，呼叫 API 時放在 Authorization header。

const API_BASE_URL = window.API_BASE_URL || 'api.php';
window.API_BASE_URL = API_BASE_URL;

const TOKEN_KEY = 'finance_token';

function getToken() {
    try { return localStorage.getItem(TOKEN_KEY); } catch { return null; }
}

function setToken(token) {
    try { localStorage.setItem(TOKEN_KEY, token); } catch { /* 無痕模式等情況 */ }
}

function clearToken() {
    try { localStorage.removeItem(TOKEN_KEY); } catch { /* ignore */ }
}

async function login(password) {
    const response = await fetch(`${API_BASE_URL}?action=login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ password })
    });
    const result = await response.json().catch(() => ({}));
    if (response.ok && result.status === 'success') {
        setToken(result.data.token);
        return { ok: true };
    }
    return { ok: false, message: result.message || '登入失敗' };
}

/**
 * 帶 token 呼叫 API。token 失效時清掉並通知 App 回到登入畫面。
 */
async function fetchWithAuth(url, options = {}) {
    const token = getToken();
    if (!token) {
        window.dispatchEvent(new Event('auth-expired'));
        return null;
    }

    options.headers = {
        'Authorization': `Bearer ${token}`,
        'Content-Type': 'application/json',
        ...options.headers
    };

    try {
        const response = await fetch(url, options);
        if (response.status === 401) {
            clearToken();
            window.dispatchEvent(new Event('auth-expired'));
            return null;
        }
        return response;
    } catch (e) {
        console.error('Network Error:', e);
        return null;
    }
}

function numberFormat(number, decimals = 2, dec_point = '.', thousands_sep = ',') {
    number = (number + '').replace(/[^0-9+\-Ee.]/g, ' ');
    const n = !isFinite(+number) ? 0 : +number;
    const prec = !isFinite(+decimals) ? 0 : Math.abs(decimals);
    const sep = (typeof thousands_sep === 'undefined') ? ',' : thousands_sep;
    const dec = (typeof dec_point === 'undefined') ? '.' : dec_point;
    let s = '';
    const toFixedFix = function (n, prec) {
        const k = Math.pow(10, prec);
        return '' + Math.round(n * k) / k;
    };
    s = (prec ? toFixedFix(n, prec) : '' + Math.round(n)).split('.');
    if (s[0].length > 3) {
        s[0] = s[0].replace(/\B(?=(?:\d{3})+(?!\d))/g, sep);
    }
    if ((s[1] || '').length < prec) {
        s[1] = s[1] || '';
        s[1] += new Array(prec - s[1].length + 1).join('0');
    }
    return s.join(dec);
}

// ===== 登入畫面 =====
const LoginView = {
  emits: ['logged-in'],
  template: `
  <div class="login-card">
    <h1>資產管理</h1>
    <p class="subtitle">個人使用，請輸入密碼</p>
    <form @submit.prevent="submit">
      <input
        v-model="password"
        type="password"
        class="input-std"
        placeholder="密碼"
        autocomplete="current-password"
        required
      />
      <p v-if="error" class="error">{{ error }}</p>
      <button type="submit" class="save-btn" :disabled="loading">
        {{ loading ? '登入中...' : '登入' }}
      </button>
    </form>
  </div>
`,
  setup(props, context) {
    const password = ref('');
    const error = ref('');
    const loading = ref(false);

    async function submit() {
      loading.value = true;
      error.value = '';
      try {
        const result = await login(password.value);
        if (result.ok) {
          password.value = '';
          context.emit('logged-in');
        } else {
          error.value = result.message;
        }
      } catch {
        error.value = '無法連線到伺服器';
      } finally {
        loading.value = false;
      }
    }
    return { password, error, loading, submit };
  }
};

// ===== 帳戶與資產頁 =====
const AccountManagerView = {
  template: `
  <div class="accounts-container">
    <div class="page-header">
      <div class="title-group">
        <h2>帳戶管理</h2>
        <p class="subtitle">資產配置與詳細列表</p>
      </div>
      <button v-if="!loading && accounts.length > 0" class="add-btn" @click="openModal()">
        <span>+</span> 新增帳戶
      </button>
    </div>

    <div v-if="loading" class="state-box">
      <span class="loader"></span> 讀取中...
    </div>

    <div v-else-if="accounts.length === 0" class="empty-state-container">
      <div class="empty-content">
        <div class="illustration">🏦</div>
        <h3>建立您的第一個金庫</h3>
        <p class="description">
          目前尚無帳戶資料。<br>
          建立後，您將可以解鎖以下功能：
        </p>
        <ul class="benefit-list">
          <li>✅ 自動生成資產配置圓餅圖</li>
          <li>✅ AI 財務健檢與建議</li>
          <li>✅ 追蹤淨資產成長趨勢</li>
        </ul>
        <button class="btn-primary-large" @click="openModal()">
          <span class="icon">＋</span> 立即新增第一個帳戶
        </button>
      </div>
    </div>

    <div v-else class="main-content-wrapper">
      
      <div class="ai-section mb-6">
        <div v-if="aiAnalysis" class="ai-box">
          <div class="ai-header">
            <span class="ai-label">AI</span> 財務健檢報告
          </div>
          <div class="ai-content">{{ aiAnalysis }}</div>
        </div>
        <div v-else-if="aiLoading" class="ai-loading">
          <span class="loader"></span> 正在分析您的財務結構...
        </div>
        <button v-else @click="fetchAIAnalysis" class="ai-btn">
          生成 AI 資產配置建議
        </button>
      </div>

      <div class="charts-wrapper mb-6">
        <div class="chart-card wide-card">
          <div class="chart-header-row">
            <h3>資產成長趨勢 (歷史淨值)</h3>
            <div class="date-controls">
              <button @click="fetchAssetHistory('1m')" class="filter-btn-sm" :class="{active: historyRange==='1m'}">1月</button>
              <button @click="fetchAssetHistory('6m')" class="filter-btn-sm" :class="{active: historyRange==='6m'}">6月</button>
              <button @click="fetchAssetHistory('1y')" class="filter-btn-sm" :class="{active: historyRange==='1y'}">1年</button>
            </div>
          </div>
          <div class="chart-box-lg">
            <canvas ref="assetHistoryChartCanvas"></canvas>
          </div>
          <p class="chart-hint-sm">* 顯示依據您手動記錄的「快照」加總，建議定期更新所有帳戶以維持準確性。</p>
        </div>

        <div class="chart-card">
          <h3>現金 vs 投資</h3>
          <div class="chart-box">
            <canvas ref="allocationChartCanvas"></canvas>
          </div>
          <div class="chart-meta">
            <span class="dot cash"></span> 現金: {{ numberFormat(chartData.cash, 0) }}
            <span class="dot invest ml-2"></span> 投資: {{ numberFormat(chartData.investment, 0) }}
          </div>
        </div>

        <div class="chart-card">
          <h3>地區配置 (台灣 vs 海外)</h3>
          <div class="chart-box">
            <canvas ref="twUsChartCanvas"></canvas>
          </div>
          <div class="chart-meta">
            <span class="dot tw-stock"></span> 台: {{ numberFormat(chartData.tw_invest, 0) }}
            <span class="dot us-stock ml-2"></span> 外: {{ numberFormat(chartData.overseas_invest, 0) }}
          </div>
        </div>

        <div class="chart-card">
          <h3>股債配置</h3>
          <div class="chart-box">
            <canvas ref="stockBondChartCanvas"></canvas>
          </div>
          <div class="chart-meta">
            <span class="dot stock"></span> 股: {{ numberFormat(chartData.stock, 0) }}
            <span class="dot bond ml-2"></span> 債: {{ numberFormat(chartData.bond, 0) }}
          </div>
        </div>

        <div class="chart-card">
          <h3>法幣 vs 加密貨幣配置</h3>
          <div class="chart-box">
            <canvas ref="currencyChartCanvas"></canvas>
          </div>
        </div>

        <div class="chart-card">
          <h3>加密貨幣分佈</h3>
          <div class="chart-box">
            <canvas ref="holdingValueChartCanvas"></canvas>
          </div>
        </div>

        <div class="chart-card">
          <h3>資產負債總覽</h3>
          <div class="chart-box">
            <canvas ref="netWorthChartCanvas"></canvas>
          </div>
        </div>

      </div>

      <div class="account-groups">
        <h3 class="list-header">詳細列表</h3>
        <div v-for="group in groupedAccounts" :key="group.type" class="account-group">
          <h4 class="group-title">{{ group.title }}</h4>
          <div class="account-list">
            <div v-for="account in group.items" :key="account.name" class="account-card">
              <div class="card-left">
                <div class="acc-name">{{ account.name }}</div>
                <div class="acc-meta">
                  <span class="badge" :class="getTypeClass(account.type)">
                    {{ typeNameMap[account.type] || account.type }}
                  </span>
                  <span class="currency">{{ account.currency_unit }}</span>
                </div>
              </div>
              
              <div class="card-right">
                <div class="acc-balance" :class="account.type === 'Liability' ? 'text-debt' : 'text-asset'">
                  {{ numberFormat(account.balance, 2) }}
                </div>
                <div class="action-buttons">
                  <button class="pill-btn update" @click="openModal(account)">
                    更新快照
                  </button>
                  <button 
                    class="text-btn view-history" 
                    @click="fetchAccountHistory(account.name)"
                    :disabled="historyLoading"
                  >
                    歷史
                  </button>
                  <button class="text-btn delete" @click="handleDelete(account.name)">刪除</button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div v-if="isHistoryModalOpen" class="modal-backdrop" @click.self="closeHistoryModal">
      <div class="modal-content history-modal">
        <div class="modal-header">
          <h3>{{ currentAccountName }} - 歷史快照</h3>
          <button @click="closeHistoryModal" class="close-btn">&times;</button>
        </div>
        <div class="modal-body">
          <div v-if="historyLoading" class="list-group">
            <li class="list-group-item">載入中...</li>
          </div>
          <div v-else-if="accountHistory.length === 0" class="list-group">
             <li class="list-group-item">此帳戶尚無歷史快照記錄。</li>
          </div>
          <ul v-else class="list-group">
            <li v-for="item in accountHistory" :key="item.snapshot_date" class="list-group-item">
              <div class="list-left">
                <span class="date">{{ item.snapshot_date }}</span>
                <span class="balance">
                  {{ numberFormat(item.balance, 2) }} {{ item.currency_unit }}
                </span>
              </div>
              <div class="list-actions-sm">
                <button class="text-btn edit-sm" @click="openModalForSnapshot(item)" title="修改該日快照">修改</button>
                <button class="text-btn delete-sm" @click="handleDeleteSnapshot(item.account_name, item.snapshot_date)" title="刪除該日快照">刪除</button>
              </div>
            </li>
          </ul>
        </div>
      </div>
    </div>

    <div v-if="isModalOpen" class="modal-overlay" @click.self="closeModal">
      <div class="modal-content">
        <div class="modal-header">
          <h3>{{ isEditMode ? '記錄資產快照' : '新增帳戶' }}</h3>
          <button class="close-btn" @click="closeModal">×</button>
        </div>
        
        <form @submit.prevent="handleSave">
          <div class="form-group">
            <label>帳戶名稱 (唯一識別)</label>
            <input type="text" v-model="form.name" required class="input-std" :disabled="isEditMode" placeholder="例如：錢包、台新銀行">
            <p v-if="isEditMode" class="hint">名稱無法修改，如需更名請刪除後重建。</p>
          </div>

          <div class="form-group">
            <label>快照日期 (生效日)</label>
            <input type="date" v-model="form.date" required class="input-std">
            <p class="hint">系統將以這天作為此餘額的記錄時間點。</p>
          </div>

          <div class="form-group">
            <label>資產類型</label>
            <select v-model="form.type" class="input-std">
              <option value="Cash">現金/活存</option>
              <option value="Stock">股票 (台灣/海外)</option>
              <option value="Bond">債券</option>
              <option value="Crypto">加密貨幣</option>
              <option value="Investment">其他投資</option>
              <option value="Liability">負債</option>
            </select>
          </div>

          <div class="form-row">
            <div class="form-group half">
              <label>快照餘額</label>
              <input type="number" v-model.number="form.balance" step="0.01" required class="input-std">
            </div>
            
            <div class="form-group half">
              <label>幣種</label>
              <div v-if="isCustomCurrency" class="custom-currency-wrapper">
                 <input type="text" v-model="form.currency" class="input-std" placeholder="代碼" required @input="forceUppercase">
                 <button type="button" class="back-btn" @click="resetCurrency" title="返回選單">↩</button>
              </div>
              <select v-else v-model="currencySelectValue" class="input-std" @change="handleCurrencyChange">
                <option v-for="c in currencyList" :key="c.code" :value="c.code">
                  {{ c.name }}
                </option>
                <option value="CUSTOM">➕ 自行輸入...</option>
              </select>
            </div>
          </div>

          <button type="submit" class="save-btn" :disabled="isSaving">
            {{ isSaving ? '儲存中...' : '儲存快照並更新' }}
          </button>
        </form>
      </div>
    </div>

  </div>
`,
  setup() {
    // 狀態變數
    const isHistoryModalOpen = ref(false);
    const currentAccountName = ref('');
    const accountHistory = ref([]);
    const historyLoading = ref(false);

    const accounts = ref([]);
    const loading = ref(true);
    const aiLoading = ref(false);
    const aiAnalysis = ref('');

    const typeNameMap = { 
        'Cash': '現金', 
        'Investment': '投資', 
        'Stock': '股票', 
        'Bond': '債券', 
        'Crypto': '加密貨幣',
        'Liability': '負債' 
    };

    const currencyList = [
      { code: 'TWD', name: '新台幣 (TWD)' }, { code: 'USD', name: '美元 (USD)' },
      { code: 'JPY', name: '日圓 (JPY)' }, { code: 'CNY', name: '人民幣 (CNY)' },
      { code: 'EUR', name: '歐元 (EUR)' }, { code: 'USDT', name: '泰達幣 (USDT)' },
      { code: 'BTC', name: '比特幣 (BTC)' }, { code: 'ETH', name: '以太幣 (ETH)' },
      { code: 'ADA', name: '艾達幣 (ADA)' }, { code: 'SOL', name: 'Solana (SOL)' },
      { code: 'USDC', name: 'USD Coin (USDC)' },
    ];

    const chartData = ref({ 
        cash: 0, investment: 0, total_assets: 0, total_liabilities: 0,
        stock: 0, bond: 0, tw_invest: 0, overseas_invest: 0 
    });
    const assetBreakdown = ref({}); 

    // Canvas Refs
    const allocationChartCanvas = ref(null);
    const twUsChartCanvas = ref(null);
    const stockBondChartCanvas = ref(null);
    const currencyChartCanvas = ref(null);
    const holdingValueChartCanvas = ref(null);
    const netWorthChartCanvas = ref(null);
    const assetHistoryChartCanvas = ref(null);
    let assetHistoryChart = null;
    const historyRange = ref('1y');

    // Chart Instances
    let allocChart = null; 
    let twUsChart = null;
    let stockBondChart = null;
    let currChart = null; 
    let holdingValueChart = null;
    let nwChart = null; 

    // Modal 與表單狀態
    const isModalOpen = ref(false);
    const isEditMode = ref(false);
    const isSaving = ref(false);
    const form = ref({ 
        name: '', 
        type: 'Cash', 
        balance: 0, 
        currency: 'TWD',
        date: new Date().toISOString().substring(0, 10)
    });

    const currencySelectValue = ref('TWD');
    const isCustomCurrency = ref(false);

    const fiatCurrencies = ['TWD', 'USD', 'JPY', 'CNY', 'EUR', 'GBP', 'HKD', 'AUD', 'CAD', 'SGD', 'KRW'];
    const typeDisplayMap = {
        'Cash': '現金及活存',
        'Stock': '股票資產 (股權)',
        'Bond': '債券資產 (債權)',
        'Crypto': '加密貨幣',
        'Investment': '其他投資',
        'Liability': '總負債'
    };
    const typeOrder = ['Cash', 'Stock', 'Bond', 'Crypto', 'Investment', 'Liability'];

    // 排序和分組
    const groupedAccounts = computed(() => {
        const grouped = {};
        typeOrder.forEach(type => { grouped[type] = []; });
        accounts.value.forEach(account => {
            const type = account.type;
            if (grouped[type]) {
                grouped[type].push(account);
            } else {
                 grouped['Investment'].push(account);
            }
        });
        const result = [];
        typeOrder.forEach(type => {
            if (grouped[type].length > 0) {
                result.push({
                    type: type,
                    title: typeDisplayMap[type],
                    items: grouped[type]
                });
            }
        });
        return result;
    });

    // --- 歷史快照功能 ---
    async function fetchAccountHistory(name) {
        historyLoading.value = true;
        currentAccountName.value = name;
        try {
            const response = await fetchWithAuth(
                `${window.API_BASE_URL}?action=get_account_history&name=${encodeURIComponent(name)}`
            );
            if (response && response.ok) {
                const result = await response.json();
                if (result.status === 'success') {
                    accountHistory.value = result.data;
                    isHistoryModalOpen.value = true;
                } else {
                    alert(`查詢歷史失敗: ${result.message}`);
                }
            }
        } catch (error) {
            console.error("Fetch history error:", error);
            alert("網路錯誤，無法獲取歷史記錄");
        } finally {
            historyLoading.value = false;
        }
    }

    async function handleDeleteSnapshot(accountName, snapshotDate) {
        if (!confirm(`確定要刪除帳戶 [${accountName}] 在 ${snapshotDate} 的歷史快照嗎？\n此操作不可逆，且會影響歷史圖表。`)) return;
        const response = await fetchWithAuth(`${window.API_BASE_URL}?action=delete_snapshot`, {
            method: 'POST', body: JSON.stringify({ account_name: accountName, snapshot_date: snapshotDate })
        });
        if (response && response.ok) {
            const result = await response.json();
            if (result.status === 'success') {
                alert(result.message);
                fetchAccountHistory(accountName);
                fetchAssetHistory();
            } else {
                alert('刪除失敗: ' + (result.message || '未知錯誤'));
            }
        }
    }

    function closeHistoryModal() {
        isHistoryModalOpen.value = false;
        accountHistory.value = [];
    }

    function openModalForSnapshot(snapshotItem) {
        closeHistoryModal();
        const sourceAccount = accounts.value.find(acc => acc.name === snapshotItem.account_name);
        const accountType = sourceAccount ? sourceAccount.type : 'Cash';
        isEditMode.value = true;
        form.value = { 
            name: snapshotItem.account_name, 
            type: accountType, 
            balance: parseFloat(snapshotItem.balance), 
            currency: snapshotItem.currency_unit,
            date: snapshotItem.snapshot_date
        };
        const currencyToSet = snapshotItem.currency_unit;
        const knownCurrency = currencyList.find(c => c.code === currencyToSet);
        if (knownCurrency) {
            currencySelectValue.value = currencyToSet;
            isCustomCurrency.value = false;
        } else {
            currencySelectValue.value = 'CUSTOM';
            isCustomCurrency.value = true;
        }
        isModalOpen.value = true;
    }

    // --- 圖表資料獲取 ---
    async function fetchAssetHistory(range = '1y') {
        // 如果沒有帳戶，不抓圖表
        if (accounts.value.length === 0) return;
        historyRange.value = range;
        const response = await fetchWithAuth(`${window.API_BASE_URL}?action=asset_history&range=${range}`);
        if (response && response.ok) {
            const result = await response.json();
            if (result.status === 'success') {
                renderAssetHistoryChart(result.data);
            }
        }
    }

    function renderAssetHistoryChart(resultData) {
        if (assetHistoryChart) assetHistoryChart.destroy();
        if (!assetHistoryChartCanvas.value) return;
        const labels = resultData.labels;
        const dataValues = resultData.data;
        if (labels.length === 0 || dataValues.length === 0) return;
        assetHistoryChart = new Chart(assetHistoryChartCanvas.value, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: '總淨值 (TWD)', data: dataValues, borderColor: '#d4a373', backgroundColor: 'rgba(212, 163, 115, 0.1)', borderWidth: 2, tension: 0.4, fill: true, pointRadius: 4, pointHoverRadius: 6
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: (ctx) => `淨值: NT$ ${numberFormat(ctx.raw, 0)}` } }, datalabels: { display: false } },
                scales: { x: { grid: { display: false } }, y: { beginAtZero: false, grid: { color: '#f0f0f0' }, ticks: { callback: function(value) { return 'NT$' + numberFormat(value, 0); }, maxTicksLimit: 8 } } }
            }
        });
    }

    // --- Modal 邏輯 ---
    function handleCurrencyChange() {
        if (currencySelectValue.value === 'CUSTOM') {
            isCustomCurrency.value = true; form.value.currency = ''; 
        } else {
            isCustomCurrency.value = false; form.value.currency = currencySelectValue.value;
        }
        // 新增帳戶時，選了加密貨幣就自動把類型設成「加密貨幣」
        if (!isEditMode.value && form.value.currency && !fiatCurrencies.includes(form.value.currency)) {
            form.value.type = 'Crypto';
        }
    }
    function resetCurrency() { isCustomCurrency.value = false; currencySelectValue.value = 'TWD'; form.value.currency = 'TWD'; }
    function forceUppercase() { form.value.currency = form.value.currency.toUpperCase(); }

    function openModal(account = null) {
      const today = new Date().toISOString().substring(0, 10);
      if (account) {
        isEditMode.value = true;
        form.value = { name: account.name, type: account.type, balance: parseFloat(account.balance), currency: account.currency_unit, date: today };
        const knownCurrency = currencyList.find(c => c.code === account.currency_unit);
        if (knownCurrency) { currencySelectValue.value = account.currency_unit; isCustomCurrency.value = false; } else { currencySelectValue.value = 'CUSTOM'; isCustomCurrency.value = true; }
      } else {
        isEditMode.value = false;
        form.value = { name: '', type: 'Cash', balance: 0, currency: 'TWD', date: today };
        resetCurrency(); 
      }
      isModalOpen.value = true;
    }
    function closeModal() { isModalOpen.value = false; }

    async function handleSave() {
      isSaving.value = true;
      const response = await fetchWithAuth(`${window.API_BASE_URL}?action=save_account`, { method: 'POST', body: JSON.stringify(form.value) });
      if (response && response.ok) {
        const result = await response.json();
        if (result.status === 'success') {
          closeModal();
          await fetchAccounts(); 
          if (accounts.value.length > 0) {
            // 等待 DOM 更新，因為 v-else 切換後 canvas 才會出現
            await nextTick(); 
            fetchChartData(); 
            fetchAssetHistory();
          }
        } else {
          alert('儲存失敗：' + result.message);
        }
      } else {
        alert('網路錯誤');
      }
      isSaving.value = false;
    }

    // --- API 函式 ---
    async function fetchAccounts() {
      // 只有初始狀態時顯示全頁 loading
      if (accounts.value.length === 0) {
          loading.value = true;
      }
      try {
        const response = await fetchWithAuth(`${window.API_BASE_URL}?action=get_accounts`);
        if (response && response.ok) {
            const result = await response.json();
            if (result.status === 'success') {
                accounts.value = result.data;
                // 如果有資料，才去抓圖表
                if (accounts.value.length > 0) {
                    await nextTick(); // 確保 DOM 渲染完畢
                    fetchChartData();
                    fetchAssetHistory();
                }
            }
        }
      } catch (e) {
          console.error(e);
      } finally {
          loading.value = false;
      }
    }

    async function handleDelete(name) {
      if (!confirm(`確定要刪除 [${name}] 嗎？這會清除該帳戶所有歷史快照和資產紀錄。`)) return;
      const response = await fetchWithAuth(`${window.API_BASE_URL}?action=delete_account`, { method: 'POST', body: JSON.stringify({ name: name }) });
      if (response && response.ok) {
          fetchAccounts();
      }
    }

    async function fetchChartData() {
      if (accounts.value.length === 0) return;
      const response = await fetchWithAuth(`${window.API_BASE_URL}?action=asset_summary`);
      if (response && response.ok) {
          const result = await response.json();
          if (result.status === 'success') {
              chartData.value = { ...result.data.charts, stock: result.data.charts.stock || 0, bond: result.data.charts.bond || 0, tw_invest: result.data.charts.tw_invest || 0, overseas_invest: result.data.charts.overseas_invest || 0 };
              assetBreakdown.value = result.data.breakdown || {};
              renderAllocationChart(); renderRegionChart(); renderStockBondChart(); renderFiatCryptoChart(); renderHoldingValueChart(); renderNetWorthChart();
          }
      }
    }

    async function fetchAIAnalysis() {
        aiLoading.value = true;
        const response = await fetchWithAuth(`${window.API_BASE_URL}?action=analyze_portfolio`);
        if (response && response.ok) {
            const result = await response.json();
            if (result.status === 'success') aiAnalysis.value = result.data;
            else aiAnalysis.value = "AI 回傳錯誤: " + result.message;
        } else {
            aiAnalysis.value = "連線失敗。";
        }
        aiLoading.value = false;
    }

    // --- 圖表渲染函式 ---
    function renderAllocationChart() {
        if (allocChart) allocChart.destroy();
        const total = chartData.value.cash + chartData.value.investment;
        if (!allocationChartCanvas.value) return; 
        allocChart = new Chart(allocationChartCanvas.value, {
            type: 'doughnut', data: { labels: ['現金', '投資'], datasets: [{ data: [chartData.value.cash, chartData.value.investment], backgroundColor: ['#A8DADC', '#457B9D'], borderWidth: 0 }] },
            options: { cutout: '65%', plugins: { legend: { display: false }, datalabels: { formatter: (value) => { if(total===0)return''; const p=Math.round((value/total)*100); return p>=5?p+'%':''; }, color: '#fff', font: { weight: 'bold', size: 12 } } } }
        });
    }
    function renderRegionChart() {
        if (twUsChart) twUsChart.destroy();
        const total = chartData.value.tw_invest + chartData.value.overseas_invest;
        if (!twUsChartCanvas.value) return;
        twUsChart = new Chart(twUsChartCanvas.value, {
            type: 'doughnut', data: { labels: ['台灣', '海外'], datasets: [{ data: [chartData.value.tw_invest, chartData.value.overseas_invest], backgroundColor: ['#E9C46A', '#264653'], borderWidth: 0 }] },
            options: { cutout: '65%', plugins: { legend: { display: false }, datalabels: { formatter: (value) => { if(total===0)return''; const p=Math.round((value/total)*100); return p>=5?p+'%':''; }, color: '#fff', font: { weight: 'bold', size: 12 } } } }
        });
    }
    function renderStockBondChart() {
        if (stockBondChart) stockBondChart.destroy();
        const total = chartData.value.stock + chartData.value.bond;
        if (!stockBondChartCanvas.value) return;
        stockBondChart = new Chart(stockBondChartCanvas.value, {
            type: 'doughnut', data: { labels: ['股票', '債券'], datasets: [{ data: [chartData.value.stock, chartData.value.bond], backgroundColor: ['#F4A261', '#2A9D8F'], borderWidth: 0 }] },
            options: { cutout: '65%', plugins: { legend: { display: false }, datalabels: { formatter: (val) => total===0?'':Math.round((val/total)*100)>5?Math.round((val/total)*100)+'%':'', color:'#fff', font:{weight:'bold'} } } }
        });
    }
    function renderFiatCryptoChart() {
        if (currChart) currChart.destroy();
        if (!currencyChartCanvas.value) return;
        let totalFiat = 0; let totalCrypto = 0;
        Object.entries(assetBreakdown.value).forEach(([currency, data]) => { if (data.twd_total <= 0) return; if (fiatCurrencies.includes(currency)) totalFiat += data.twd_total; else totalCrypto += data.twd_total; });
        const total = totalFiat + totalCrypto;
        currChart = new Chart(currencyChartCanvas.value, {
            type: 'doughnut', data: { labels: ['法幣', '加密貨幣'], datasets: [{ data: [totalFiat, totalCrypto], backgroundColor: ['#A5A58D', '#6B705C'], borderWidth: 0 }] },
            options: { cutout: '65%', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, datalabels: { formatter: (value) => { if (total === 0) return ''; const p = Math.round((value / total) * 100); return p >= 3 ? p + '%' : ''; }, color: '#fff', font: { weight: 'bold', size: 12 } } } }
        });
    }
    function renderHoldingValueChart() {
        if (holdingValueChart) holdingValueChart.destroy();
        if (!holdingValueChartCanvas.value) return;
        const sortedItems = Object.entries(assetBreakdown.value).filter(([key, val]) => !fiatCurrencies.includes(key) && val.twd_total > 0).map(([currency, data]) => ({ currency, value: data.twd_total })).sort((a, b) => b.value - a.value);
        const labels = sortedItems.map(i => i.currency); const dataValues = sortedItems.map(i => i.value); const total = dataValues.reduce((a,b) => a+b, 0);
        holdingValueChart = new Chart(holdingValueChartCanvas.value, {
            type: 'doughnut', data: { labels: labels, datasets: [{ data: dataValues, backgroundColor: ['#0077B6', '#0096C7', '#00B4D8', '#48CAE4', '#90E0EF', '#ADE8F4', '#CAF0F8'], borderWidth: 0 }] },
            options: { cutout: '65%', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, datalabels: { formatter: (value, ctx) => { if (total === 0) return ''; const p = Math.round((value / total) * 100); return p >= 5 ? ctx.chart.data.labels[ctx.dataIndex] + ' ' + p + '%' : ''; }, color: '#fff', font: { size: 11, weight: 'bold' } } } }
        });
    }
    function renderNetWorthChart() {
        if (nwChart) nwChart.destroy();
        if (!netWorthChartCanvas.value) return;
        nwChart = new Chart(netWorthChartCanvas.value, {
            type: 'bar', data: { labels: ['資產', '負債'], datasets: [{ label: '金額', data: [chartData.value.total_assets, chartData.value.total_liabilities], backgroundColor: ['#8fbc8f', '#d67a7a'], borderRadius: 6 }] },
            options: { indexAxis: 'y', plugins: { legend: { display: false }, datalabels: { display: false } }, scales: { x: { display: false }, y: { grid: { display: false } } } }
        });
    }
    function getTypeClass(type) { return type === 'Liability' ? 'badge-debt' : 'badge-asset'; }

    onMounted(() => {
        fetchAccounts();
    });
    return { numberFormat, isHistoryModalOpen, currentAccountName, accountHistory, historyLoading, accounts, loading, aiLoading, aiAnalysis, typeNameMap, currencyList, chartData, assetBreakdown, allocationChartCanvas, twUsChartCanvas, stockBondChartCanvas, currencyChartCanvas, holdingValueChartCanvas, netWorthChartCanvas, assetHistoryChartCanvas, historyRange, isModalOpen, isEditMode, isSaving, form, currencySelectValue, isCustomCurrency, fiatCurrencies, typeDisplayMap, typeOrder, groupedAccounts, fetchAccountHistory, handleDeleteSnapshot, closeHistoryModal, openModalForSnapshot, fetchAssetHistory, renderAssetHistoryChart, handleCurrencyChange, resetCurrency, forceUppercase, openModal, closeModal, handleSave, fetchAccounts, handleDelete, fetchChartData, fetchAIAnalysis, renderAllocationChart, renderRegionChart, renderStockBondChart, renderFiatCryptoChart, renderHoldingValueChart, renderNetWorthChart, getTypeClass };
  }
};

// ===== 主程式 =====
createApp({
  components: { LoginView, AccountManagerView },
  template: `
  <div class="app-layout">
    <div v-if="!isLoggedIn" class="onboarding-container">
      <LoginView @logged-in="isLoggedIn = true" />
    </div>

    <div v-else class="authenticated-view">
      <nav class="navbar">
        <div class="nav-container">
          <div class="nav-brand"><span class="brand-text">資產管理</span></div>
          <div class="nav-user">
            <button class="nav-item" @click="logout">登出</button>
          </div>
        </div>
      </nav>

      <main class="main-content">
        <AccountManagerView />
      </main>
    </div>
  </div>
`,
  setup() {
    const isLoggedIn = ref(!!getToken());
    function logout() {
      clearToken();
      isLoggedIn.value = false;
    }
    const onAuthExpired = () => { isLoggedIn.value = false; };
    onMounted(() => window.addEventListener('auth-expired', onAuthExpired));
    onUnmounted(() => window.removeEventListener('auth-expired', onAuthExpired));
    return { isLoggedIn, logout };
  }
}).mount('#app');
})();
