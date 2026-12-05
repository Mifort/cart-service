<template>
  <main class="page">
    <header class="header">
      <p class="eyebrow">Спортпит и мерч</p>
      <h1>Корзина</h1>
      <p class="lead">
        Два юрлица, акции категорий и промокод считаются на сервере.
        Порог бесплатной доставки и подарка — {{ formatMoney(catalog?.order_threshold) }}.
      </p>
    </header>

    <p v-if="loadError" class="message">{{ loadError }}</p>
    <p v-else-if="!catalog" class="muted">Загружаем каталог.</p>

    <div v-else class="layout">
      <section class="panel">
        <h2>Товары</h2>
        <ul class="products">
          <li v-for="product in catalog.products" :key="product.id">
            <div>
              <strong>{{ product.name }}</strong>
              <span>{{ product.legal_entity_name }}</span>
            </div>
            <div class="buy">
              <span>{{ formatMoney(product.price) }}</span>
              <input v-model.number="quantities[product.id]" type="number" min="0" step="1" />
            </div>
          </li>
        </ul>

        <label class="check">
          <input v-model="registered" type="checkbox" />
          <span>Я зарегистрирован, скидка {{ catalog.registered_discount_percent }}%</span>
        </label>

        <label class="field">
          Промокод
          <input v-model="promoCode" type="text" autocomplete="off" placeholder="FIT10" />
        </label>

        <fieldset>
          <legend>Доставка</legend>
          <label>
            <input v-model="delivery" type="radio" value="standard" />
            Обычная, {{ formatMoney(catalog.delivery.standard) }}
          </label>
          <label>
            <input v-model="delivery" type="radio" value="express" />
            Экспресс, {{ formatMoney(catalog.delivery.express) }}, бесплатной не бывает
          </label>
        </fieldset>

        <button type="button" :disabled="pending" @click="calculate">
          {{ pending ? 'Считаем' : 'Рассчитать' }}
        </button>
        <p v-if="error" class="message">{{ error }}</p>
      </section>

      <section class="panel result">
        <h2>Расчёт</h2>
        <p v-if="!result" class="muted">Добавьте товары и нажмите «Рассчитать».</p>
        <template v-else>
          <ul class="lines">
            <li v-for="line in result.lines" :key="line.product_id">
              <div>
                <strong>{{ line.name }}</strong>
                <span>× {{ line.qty }} · {{ discounts(line) }}</span>
              </div>
              <strong class="money">{{ formatMoney(line.line_total) }}</strong>
            </li>
          </ul>

          <p v-if="result.gift" class="gift">Подарок: {{ result.gift.name }}</p>
          <dl>
            <div>
              <dt>Товары</dt>
              <dd>{{ formatMoney(result.subtotal) }}</dd>
            </div>
            <div>
              <dt>Доставка</dt>
              <dd>{{ result.delivery.free ? 'бесплатно' : formatMoney(result.delivery.price) }}</dd>
            </div>
            <div class="total">
              <dt>Итого</dt>
              <dd>{{ formatMoney(result.total) }}</dd>
            </div>
          </dl>
          <h3>Два платежа</h3>
          <ul class="payments">
            <li v-for="payment in result.payments" :key="payment.legal_entity">
              <span>{{ payment.name }}</span>
              <strong>{{ formatMoney(payment.amount) }}</strong>
            </li>
          </ul>
        </template>
      </section>
    </div>
  </main>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';

const catalog = ref(null);
const quantities = reactive({});
const registered = ref(false);
const promoCode = ref('');
const delivery = ref('standard');
const result = ref(null);
const error = ref('');
const loadError = ref('');
const pending = ref(false);

// Загружает каталог и обнуляет количества.
onMounted(async () => {
  try {
    const response = await fetch('/api/catalog');
    if (!response.ok) {
      throw new Error('Каталог не открылся.');
    }
    catalog.value = await response.json();
    for (const product of catalog.value.products) {
      quantities[product.id] = 0;
    }
  } catch (reason) {
    loadError.value = reason instanceof Error ? reason.message : 'Каталог не открылся.';
  }
});

// Отправляет корзину на расчёт и показывает итог или ошибку.
async function calculate() {
  error.value = '';
  const items = Object.entries(quantities)
    .filter(([, qty]) => Number.isInteger(qty) && qty > 0)
    .map(([product_id, qty]) => ({ product_id, qty }));
  if (items.length === 0) {
    error.value = 'Добавьте хотя бы один товар.';
    result.value = null;
    return;
  }

  pending.value = true;
  try {
    const response = await fetch('/api/cart', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        items,
        registered: registered.value,
        promo_code: promoCode.value.trim(),
        delivery: delivery.value,
      }),
    });
    const payload = await response.json();
    if (!response.ok) {
      result.value = null;
      error.value = payload.message || 'Не удалось посчитать корзину.';
      return;
    }
    result.value = payload;
  } catch {
    result.value = null;
    error.value = 'Сервис расчёта не ответил.';
  } finally {
    pending.value = false;
  }
}

// Собирает подпись скидок одной строки.
function discounts(line) {
  const parts = [];
  if (line.category_discount_percent) {
    parts.push(`категория ${line.category_discount_percent}%`);
  }
  if (line.registered_discount_percent) {
    parts.push(`покупатель ${line.registered_discount_percent}%`);
  }
  if (line.promo_discount_percent) {
    parts.push(`промокод ${line.promo_discount_percent}%`);
  }
  return parts.length ? parts.join(', ') : 'нет';
}

// Форматирует сумму в рублях.
function formatMoney(amount) {
  if (amount === undefined || amount === null) {
    return '';
  }
  return `${new Intl.NumberFormat('ru-RU').format(amount)} ₽`;
}
</script>

<style>
:root {
  color: #1c1915;
  background: #f4f0e8;
  font-family: Georgia, "Iowan Old Style", serif;
}

body {
  margin: 0;
}

.page {
  max-width: 1040px;
  margin: 0 auto;
  padding: 32px 20px 64px;
}

.eyebrow {
  margin: 0;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  font-family: "Segoe UI", sans-serif;
  font-size: 12px;
}

h1, h2, h3 {
  font-weight: 600;
}

h1 {
  margin: 8px 0;
  font-size: 40px;
}

.lead, .muted {
  color: #5c564c;
}

.layout {
  display: grid;
  grid-template-columns: 1.2fr 0.8fr;
  gap: 20px;
}

.panel {
  background: #fffdf8;
  border: 1px solid #ddd4c4;
  padding: 20px;
}

.products {
  list-style: none;
  margin: 0;
  padding: 0;
}

.products li, dl div {
  display: flex;
  justify-content: space-between;
  gap: 16px;
  padding: 12px 0;
  border-bottom: 1px solid #eee6d8;
}

.products span {
  display: block;
  color: #6d675d;
  font-family: "Segoe UI", sans-serif;
  font-size: 13px;
}

.buy {
  display: flex;
  align-items: center;
  gap: 12px;
}

input[type="number"], input[type="text"] {
  width: 72px;
  border: 1px solid #cfc4b0;
  background: #fff;
  padding: 6px 8px;
  font: inherit;
}

input[type="text"] {
  width: 100%;
  box-sizing: border-box;
}

.field, fieldset, .check {
  display: grid;
  gap: 8px;
  margin-top: 16px;
}

fieldset {
  border: 0;
  padding: 0;
}

button {
  margin-top: 16px;
  border: 0;
  background: #243126;
  color: #f4f0e8;
  padding: 10px 16px;
  font: inherit;
  cursor: pointer;
}

button:disabled {
  opacity: 0.6;
}

.message {
  color: #8a2e24;
}

.lines, .payments {
  list-style: none;
  margin: 0;
  padding: 0;
}

.lines li, .payments li, dl div {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 16px;
  padding: 12px 0;
  border-bottom: 1px solid #eee6d8;
}

.money, .total dd, .payments strong {
  white-space: nowrap;
}

.gift {
  margin: 16px 0 0;
}

dl {
  margin: 8px 0 0;
}

.total {
  font-size: 20px;
}

@media (max-width: 800px) {
  .layout {
    grid-template-columns: 1fr;
  }
}
</style>
