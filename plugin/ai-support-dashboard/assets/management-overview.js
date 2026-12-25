document.addEventListener('DOMContentLoaded', function () {
  const button = document.querySelector('[data-aisd-print]');
  if (button) {
    button.addEventListener('click', function () {
      window.print();
    });
  }
  const period = document.querySelector('.aisd-controls [name="period"]');
  const dates = document.querySelector('[data-aisd-custom]');
  if (period && dates) {
    const update = function () {
      dates.hidden = period.value !== 'custom';
    };
    period.addEventListener('change', update);
    update();
  }
});
