// Cart page. Every number shown comes from the API; the page computes nothing itself.
import { createApp, onMounted, reactive, ref, watch } from './vendor/vue.esm-browser.prod.js';

// Demo values from data/catalog.json. In production the buyer comes from the login session.
const DEMO_CUSTOMERS = [
    { id: '', label: 'Guest' },
    { id: 'c-1001', label: 'Registered buyer c-1001' },
    { id: 'c-1002', label: 'Registered buyer c-1002' },
];

const PROMO_CODE_REASONS = {
    unknown: 'no such code',
    expired: 'the code has expired',
    min_order_amount_not_reached: 'the order is below the minimum amount for this code',
};

const RECALCULATE_DELAY_MS = 250;
const money = new Intl.NumberFormat('ru-RU');

createApp({
    setup() {
        const products = ref([]);
        const productsError = ref(null);
        const cart = reactive({ items: [], customerId: '', promoCode: '', deliveryMethod: 'standard' });
        const result = ref(null);
        const error = ref(null);
        const loading = ref(false);

        let lastRequestId = 0;
        let timer = null;

        onMounted(async () => {
            try {
                const response = await fetch('/api/products');
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                products.value = (await response.json()).products;
            } catch (e) {
                productsError.value = `Could not load products: ${e.message}`;
            }
        });

        function add(product) {
            const item = cart.items.find((i) => i.product_id === product.id);
            if (item) {
                item.quantity++;
            } else {
                cart.items.push({ product_id: product.id, name: product.name, quantity: 1 });
            }
        }

        function changeQuantity(item, delta) {
            item.quantity = Math.max(1, item.quantity + delta);
        }

        function remove(item) {
            cart.items.splice(cart.items.indexOf(item), 1);
        }

        async function recalculate() {
            const requestId = ++lastRequestId; // a newer request makes older responses stale
            if (cart.items.length === 0) {
                result.value = null;
                error.value = null;
                loading.value = false;
                return;
            }

            loading.value = true;
            const body = {
                items: cart.items.map(({ product_id, quantity }) => ({ product_id, quantity })),
                customer_id: cart.customerId || null,
                promo_code: cart.promoCode.trim() || null,
                delivery_method: cart.deliveryMethod,
            };

            try {
                const response = await fetch('/api/cart/calculate', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(body),
                });
                const data = await response.json();
                if (requestId !== lastRequestId) {
                    return;
                }
                result.value = response.ok ? data : null;
                error.value = response.ok ? null : data.error;
            } catch (e) {
                if (requestId === lastRequestId) {
                    result.value = null;
                    error.value = { message: `Network error: ${e.message}`, details: [] };
                }
            } finally {
                if (requestId === lastRequestId) {
                    loading.value = false;
                }
            }
        }

        watch(cart, () => {
            clearTimeout(timer);
            timer = setTimeout(recalculate, RECALCULATE_DELAY_MS);
        }, { deep: true });

        return {
            products,
            productsError,
            cart,
            result,
            error,
            loading,
            demoCustomers: DEMO_CUSTOMERS,
            add,
            changeQuantity,
            remove,
            lineResult: (productId) => result.value?.lines.find((line) => line.product_id === productId),
            discountLabel: (discount) => (discount.type === 'promo_code' ? `Promo code ${discount.name}` : discount.name),
            reasonText: (reason) => `not applied, ${PROMO_CODE_REASONS[reason] ?? reason}`,
            rub: (amount) => `${money.format(amount)} ₽`,
        };
    },
}).mount('#app');
