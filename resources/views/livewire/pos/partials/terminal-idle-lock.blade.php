<div
    x-data="{
        timeout: null,
        locked: @js($this->terminalIsLocked()),
        minutes: @js($autoLockMinutes),
        checking: false,
        invalidPin: false,
        init() {
            if (this.locked) this.$nextTick(() => this.$refs.lockDialog.showModal());
            else this.resetTimer();
        },
        destroy() { clearTimeout(this.timeout); },
        resetTimer() {
            clearTimeout(this.timeout);
            if (!this.locked) this.timeout = setTimeout(() => this.lock(), this.minutes * 60000);
        },
        async lock() {
            this.locked = true;
            this.$refs.lockDialog.showModal();
            await $wire.lockTerminal();
        },
        async unlock() {
            if (this.checking) return;
            this.checking = true;
            this.invalidPin = false;
            const pin = this.$refs.unlockPin.value;
            this.$refs.unlockPin.value = '';
            try {
                if (await $wire.unlockTerminal(pin)) {
                    this.locked = false;
                    this.$refs.lockDialog.close();
                    this.resetTimer();
                } else {
                    this.invalidPin = true;
                }
            } catch {
                this.invalidPin = true;
            } finally {
                this.checking = false;
            }
        },
    }"
    @pointerdown.window="resetTimer()"
    @keydown.window="resetTimer()"
    @scroll.window="resetTimer()"
>
    <dialog wire:ignore.self x-ref="lockDialog" @cancel.prevent class="w-full max-w-sm rounded-xl border border-border bg-card p-6 text-foreground"
            aria-labelledby="pos-idle-title">
        <form @submit.prevent="unlock()" class="space-y-4">
            <h2 id="pos-idle-title" class="text-lg font-semibold">Terminal terkunci</h2>
            <label for="pos-unlock-pin" class="block text-sm">Masukkan PIN kasir untuk melanjutkan.</label>
            <input x-ref="unlockPin" id="pos-unlock-pin" type="password" inputmode="numeric" maxlength="6" required autofocus
                   autocomplete="off" class="min-h-[44px] w-full rounded-lg border border-border bg-background px-3 text-foreground">
            <p x-show="invalidPin" x-cloak role="alert" class="text-sm text-destructive">PIN tidak dapat diverifikasi. Coba lagi.</p>
            <button type="submit" :disabled="checking" class="min-h-[44px] min-w-[44px] rounded-lg bg-primary px-4 text-primary-foreground">
                Buka kunci
            </button>
        </form>
    </dialog>
</div>
