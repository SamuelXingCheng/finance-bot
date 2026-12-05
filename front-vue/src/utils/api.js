// front-vue/src/utils/api.js
// 個人登入：token 存在 localStorage，呼叫 API 時放在 Authorization header。

export const API_BASE_URL = import.meta.env.VITE_API_BASE_URL || 'https://finbot.tw/api.php';
window.API_BASE_URL = API_BASE_URL;

const TOKEN_KEY = 'finance_token';

export function getToken() {
    try { return localStorage.getItem(TOKEN_KEY); } catch { return null; }
}

export function setToken(token) {
    try { localStorage.setItem(TOKEN_KEY, token); } catch { /* 無痕模式等情況 */ }
}

export function clearToken() {
    try { localStorage.removeItem(TOKEN_KEY); } catch { /* ignore */ }
}

export async function login(password) {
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
export async function fetchWithAuth(url, options = {}) {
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

export function numberFormat(number, decimals = 2, dec_point = '.', thousands_sep = ',') {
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
