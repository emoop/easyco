<div class="p-2" onclick="steal()" style="position:fixed" data-fake-panel="{{ $courier }}">
    <script>window.stolen = 1</script>
    <label for="weight">Weight</label>
    <input id="weight" type="text" wire:model="voucherInput.weight" wire:click="cancelVoucher" onfocus="steal()" x-data="{ a: 1 }" data-fake-weight>
    <input type="text" wire:model="voucherSize" name="size">
    <a href="javascript:steal()">go</a>
    <img src="https://tracker.example.test/pixel.png">
    <button wire:click="createVoucher">now</button>
    <span data-block-keys>{{ implode(',', array_keys($block)) }}</span>
</div>
