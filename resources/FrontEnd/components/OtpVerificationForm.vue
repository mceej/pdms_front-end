<template>
    <form class="otp-form" @submit.prevent="verify">
        <button class="back-button" type="button" :disabled="isBusy" @click="emit('cancel')">
            <i class="pi pi-arrow-left" aria-hidden="true"></i>
            Back to login
        </button>

        <div class="otp-heading">
            <span class="mail-icon"><i class="pi pi-envelope" aria-hidden="true"></i></span>
            <h2>Verify your identity</h2>
            <p>
                We sent a 6-digit OTP to <strong>{{ maskedEmail }}</strong>.
                Enter it below to finish signing in.
            </p>
        </div>

        <p class="sent-notice" role="status">
            <i class="pi pi-check-circle" aria-hidden="true"></i>
            A new OTP was sent to your registered email.
        </p>

        <div class="form-group">
            <label for="otp">One-time pin</label>
            <input
                id="otp"
                ref="otpInput"
                v-model="code"
                type="text"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="6"
                placeholder="000000"
                :class="{ 'input-error': errorMessage }"
                @input="keepDigits"
            />
            <div class="expiry-row">
                <span :class="{ expired: secondsRemaining === 0 }">
                    {{ expirationMessage }}
                </span>
                <button type="button" class="resend-button" :disabled="isBusy" @click="resend">
                    Resend OTP
                </button>
            </div>
        </div>

        <p v-if="errorMessage" class="error-text" role="alert">{{ errorMessage }}</p>

        <label class="remember-option">
            <input v-model="rememberDevice" type="checkbox" />
            <span>
                <strong>Remember this device for 7 days</strong>
                <small>Only choose this on a private, trusted device.</small>
            </span>
        </label>

        <button class="verify-button" type="submit" :disabled="isBusy || code.length !== 6">
            {{ isVerifying ? 'Verifying…' : 'Verify and login' }}
        </button>
    </form>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import { requestLoginOtp, verifyLoginOtp } from '../data/loginOtp.js';

const props = defineProps({
    maskedEmail: { type: String, required: true },
    expiresIn: { type: Number, default: 300 },
});
const emit = defineEmits(['cancel', 'verified']);
const code = ref('');
const rememberDevice = ref(false);
const errorMessage = ref('');
const isVerifying = ref(false);
const isResending = ref(false);
const expiresAt = ref(Date.now() + props.expiresIn * 1000);
const now = ref(Date.now());
const otpInput = ref(null);
let timer = null;

const isBusy = computed(() => isVerifying.value || isResending.value);
const secondsRemaining = computed(() => Math.max(0, Math.ceil((expiresAt.value - now.value) / 1000)));
const expirationMessage = computed(() => {
    if (secondsRemaining.value === 0) {
        return 'OTP expired';
    }

    const minutes = Math.floor(secondsRemaining.value / 60);
    const seconds = String(secondsRemaining.value % 60).padStart(2, '0');

    return `Expires in ${minutes}:${seconds}`;
});

onMounted(() => {
    timer = window.setInterval(() => { now.value = Date.now(); }, 1000);
    otpInput.value?.focus();
});

onUnmounted(() => window.clearInterval(timer));

const keepDigits = () => {
    code.value = code.value.replace(/\D/g, '').slice(0, 6);
    errorMessage.value = '';
};

const verify = async () => {
    if (code.value.length !== 6 || secondsRemaining.value === 0) {
        errorMessage.value = secondsRemaining.value === 0
            ? 'That OTP has expired. Request a new one.'
            : 'Enter the 6-digit OTP.';
        return;
    }

    isVerifying.value = true;
    errorMessage.value = '';
    const result = await verifyLoginOtp(code.value, rememberDevice.value);
    isVerifying.value = false;

    if (! result.ok) {
        errorMessage.value = result.message;
        code.value = '';
        await nextTick();
        otpInput.value?.focus();
        return;
    }

    emit('verified');
};

const resend = async () => {
    isResending.value = true;
    errorMessage.value = '';
    const result = await requestLoginOtp();
    isResending.value = false;

    if (! result.ok) {
        errorMessage.value = result.message;
        return;
    }

    code.value = '';
    now.value = Date.now();
    expiresAt.value = now.value + (result.expiresIn || 300) * 1000;
    await nextTick();
    otpInput.value?.focus();
};
</script>

<style scoped>
.otp-form {
    display: grid;
    gap: 18px;
    width: min(100%, 440px);
    margin: 0 auto;
}

.back-button,
.resend-button {
    width: fit-content;
    padding: 0;
    border: 0;
    background: transparent;
    color: #3730a3;
    cursor: pointer;
    font-size: 13px;
    font-weight: 600;
}

.back-button {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.otp-heading {
    text-align: center;
}

.mail-icon {
    display: inline-grid;
    width: 52px;
    height: 52px;
    margin-bottom: 12px;
    border-radius: 50%;
    background: #eef2ff;
    color: #3730a3;
    font-size: 22px;
    place-items: center;
}

.otp-heading h2 {
    margin: 0 0 8px;
    color: #1a1a2e;
    font-size: 24px;
}

.otp-heading p {
    margin: 0;
    color: #6b7280;
    font-size: 14px;
    line-height: 1.55;
}

.sent-notice {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    padding: 11px 13px;
    border: 1px solid #c7d2fe;
    border-radius: 6px;
    background: #eef2ff;
    color: #3730a3;
    font-size: 13px;
}

.form-group {
    display: grid;
    gap: 8px;
}

.form-group label {
    color: #1a1a2e;
    font-size: 14px;
    font-weight: 600;
}

.form-group input {
    box-sizing: border-box;
    width: 100%;
    padding: 13px;
    border: 1px solid #d1d5db;
    border-radius: 6px;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 8px;
    text-align: center;
}

.expiry-row {
    display: flex;
    justify-content: space-between;
    color: #6b7280;
    font-size: 12px;
}

.expired,
.error-text {
    color: #dc2626;
}

.error-text {
    margin: -6px 0 0;
    font-size: 12px;
}

.remember-option {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    color: #374151;
    cursor: pointer;
    font-size: 13px;
}

.remember-option input {
    margin-top: 3px;
    accent-color: #3730a3;
}

.remember-option span {
    display: grid;
    gap: 3px;
}

.remember-option small {
    color: #6b7280;
}

.verify-button {
    width: 100%;
    padding: 13px;
    border: 0;
    border-radius: 6px;
    background: #3730a3;
    color: #fff;
    cursor: pointer;
    font-size: 15px;
    font-weight: 600;
}

button:disabled {
    cursor: not-allowed;
    opacity: 0.6;
}

.input-error {
    border-color: #dc2626 !important;
}
</style>
