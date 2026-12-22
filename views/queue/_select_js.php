<script>
// UI-01 批量通过: 全选 + count of ticked rows; the button waits for at least one.
(function () {
    var f = document.getElementById('aqForm');
    if (!f) return;
    var all = document.getElementById('aqAll'), cnt = document.getElementById('aqCount'), btn = document.getElementById('aqSubmit');
    var boxes = Array.prototype.slice.call(f.querySelectorAll('.aq-one'));
    function upd() {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        if (cnt) cnt.textContent = n ? cnt.getAttribute('data-tpl').replace('%s', n) : '';
        if (btn) btn.disabled = n === 0;
        if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
    }
    if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); upd(); });
    boxes.forEach(function (b) { b.addEventListener('change', upd); });
    upd();
})();
</script>
