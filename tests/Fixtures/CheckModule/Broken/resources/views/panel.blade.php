<style>.mine { color: red; }</style>
<div class="ec-panel-grid mine" style="color: blue" x-data="{ open: false }">
    <button type="button" @click="open = true" :class="{ a: open }">Go</button>
    <form><input class="ec-field" type="text" wire:model="order.weight" onclick="go()"></form>
    <input class="ec-field" type="text" wire:model="voucherInput.weight" wire:click="save">
    <script>alert(1)</script>
</div>
