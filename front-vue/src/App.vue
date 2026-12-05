<template>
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
</template>

<script setup>
import { ref, onMounted, onUnmounted } from 'vue';
import { getToken, clearToken } from '@/utils/api';
import LoginView from './views/LoginView.vue';
import AccountManagerView from './views/AccountManagerView.vue';

const isLoggedIn = ref(!!getToken());

function logout() {
  clearToken();
  isLoggedIn.value = false;
}

const onAuthExpired = () => { isLoggedIn.value = false; };
onMounted(() => window.addEventListener('auth-expired', onAuthExpired));
onUnmounted(() => window.removeEventListener('auth-expired', onAuthExpired));
</script>

<style>
/* =========================================
   ★★★ 全域設定 (無 Scoped) ★★★
   ========================================= */
* {
  box-sizing: border-box;
}

:root {
  --bg-nav: #ffffff;
  --text-primary: #5A483C;
  --text-secondary: #999999;
  --text-accent: #d4a373;
  --bg-main: #f9f7f2;
}

/* 🌟 強制解除父層 overflow 限制，讓 sticky 生效 */
.app-layout, 
.main-content {
  overflow: visible !important;
  height: auto !important;
}

body {
  overflow-y: auto;
  margin: 0;
  font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  background-color: var(--bg-main);
}
</style>

<style scoped>
/* =========================================
   ★★★ 組件樣式 (有 Scoped) ★★★
   ========================================= */

.onboarding-container {
  min-height: 100vh;
  /* 支援手機瀏覽器動態高度 */
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  padding: 20px;
}

/* --- 導覽列 (Navbar) --- */
.navbar { 
  background-color: var(--bg-nav); 
  box-shadow: 0 2px 10px rgba(0,0,0,0.03); 
  position: sticky; 
  top: 0; 
  z-index: 100; /* 層級設定正確 */
  height: 60px; 
  display: flex; 
  align-items: center; 
  width: 100%; 
}

.nav-container { 
  width: 100%; 
  max-width: 800px; 
  margin: 0 auto; 
  padding: 0 16px; 
  display: flex; 
  justify-content: space-between; 
  align-items: center; 
}

.nav-brand { 
  display: flex; 
  align-items: center; 
  gap: 6px; 
  font-size: 1.2rem; 
  font-weight: 700; 
  color: var(--text-primary);
  flex-shrink: 0; 
}

.nav-item { 
  background: transparent; 
  border: none; 
  padding: 6px 12px; 
  border-radius: 20px; 
  color: var(--text-secondary); 
  font-size: 0.85rem; 
  font-weight: 500; 
  cursor: pointer; 
  transition: all 0.3s ease; 
}

.nav-item.active { 
  background-color: #ffffff; 
  color: var(--text-accent); 
  box-shadow: 0 2px 8px rgba(0,0,0,0.05); 
  font-weight: 600; 
}

.nav-user { 
  display: flex; 
  align-items: center; 
  flex-shrink: 0; 
}

/* --- Main Content --- */
.main-content { 
  flex: 1; 
  width: 100%; 
  max-width: 800px; 
  margin: 0 auto; 
  padding: 20px 16px; 
}

/* 手機版優化 */
@media (max-width: 480px) {
  .nav-container { padding: 0 8px; }
  .nav-brand { font-size: 1rem; gap: 4px; }
  .nav-item { padding: 5px 8px; font-size: 0.8rem; }
  .main-content { padding: 16px 12px; }
}
</style>