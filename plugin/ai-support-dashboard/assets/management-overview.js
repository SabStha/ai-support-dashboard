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

// Both original server-rendered tables stay available without JavaScript.
document.addEventListener('DOMContentLoaded', function () {
  const group = document.querySelector('.aisd-app [data-ad-switch]');
  if (!group) return;
  const buttons = [...group.querySelectorAll('button')];
  function show(selected) {
    for (const button of buttons) {
      const panel = document.getElementById(button.getAttribute('aria-controls'));
      panel.hidden = button !== selected;
      button.setAttribute('aria-pressed', String(button === selected));
    }
  }
  buttons.forEach(button => button.addEventListener('click', () => show(button)));
  show(buttons.find(button => !button.disabled));
  group.hidden = false;
});

