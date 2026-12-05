<template>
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
</template>

<script setup>
import { ref } from 'vue';
import { login } from '@/utils/api';

const emit = defineEmits(['logged-in']);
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
      emit('logged-in');
    } else {
      error.value = result.message;
    }
  } catch {
    error.value = '無法連線到伺服器';
  } finally {
    loading.value = false;
  }
}
</script>

<style scoped>
.login-card { background: #fff; border-radius: 20px; padding: 40px 24px; width: 100%; max-width: 340px; border: 1px solid #f0ebe5; box-shadow: var(--shadow-soft); text-align: center; }
h1 { font-size: 1.4rem; color: var(--text-primary); margin: 0 0 6px; }
.subtitle { color: var(--text-secondary); font-size: 0.9rem; margin: 0 0 24px; }
.input-std { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 8px; font-size: 1rem; height: 44px; background: #f9f9f9; outline: none; }
.input-std:focus { border-color: #d4a373; background: #fff; }
.save-btn { width: 100%; padding: 12px; background: #d4a373; color: #fff; border: none; border-radius: 10px; font-size: 1rem; font-weight: bold; cursor: pointer; margin-top: 16px; }
.save-btn:disabled { background: #e0d0c0; cursor: wait; }
.error { color: #d67a7a; font-size: 0.85rem; margin: 8px 0 0; }
</style>
