(function () {
  'use strict';
  // Bring the section or group a legacy ?tab=, a save redirect or ?turn_id= points at into view.
  var target = document.querySelector('.aisd-settings [data-aisd-focus]');
  if (target) {
    target.scrollIntoView({block: 'start'});
  }
  // A required field inside a closed disclosure cannot show its validation message: open its parents first.
  document.addEventListener('invalid', function (event) {
    var node = event.target;
    if (!node.closest || !node.closest('.aisd-settings')) {
      return;
    }
    for (var d = node.closest('details'); d; d = d.parentElement && d.parentElement.closest('details')) {
      d.open = true;
    }
  }, true);
}());
