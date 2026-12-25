(function () {
	'use strict';
	// Reorder destination cards with up/down buttons; hidden order[] inputs follow DOM order.
	var chain = document.getElementById('fsc-chain');
	if (chain) {
		chain.addEventListener('click', function (e) {
			var btn = e.target.closest('.fsc-up, .fsc-down');
			if (!btn) { return; }
			var item = btn.closest('.fsc-chain-item');
			if (btn.classList.contains('fsc-up') && item.previousElementSibling) {
				chain.insertBefore(item, item.previousElementSibling);
			} else if (btn.classList.contains('fsc-down') && item.nextElementSibling) {
				chain.insertBefore(item.nextElementSibling, item);
			}
			btn.focus();
		});
	}
	// Delete stays disabled until the confirmation box is ticked.
	var confirmBox = document.getElementById('fsc-confirm');
	var del = document.getElementById('fsc-delete');
	if (confirmBox && del) {
		confirmBox.addEventListener('change', function () { del.disabled = !confirmBox.checked; });
	}
})();
