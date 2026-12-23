(function () {
  'use strict';
  // Heatmap: show a cell's count on hover or keyboard focus; arrow keys move a single tab stop (roving tabindex).
  var table = document.querySelector('.aisd-trends [data-heatmap]');
  var info = document.querySelector('.aisd-trends [data-heat-info]');
  if (!table || !info) {
    return;
  }
  var rows = Array.prototype.map.call(table.tBodies[0].rows, function (row) {
    return Array.prototype.filter.call(row.cells, function (cell) {
      return cell.tagName === 'TD';
    });
  });
  if (!rows.length || !rows[0].length) {
    return;
  }
  rows[0][0].tabIndex = 0;
  var show = function (cell) {
    info.textContent = cell.getAttribute('aria-label') || '';
  };
  table.addEventListener('mouseover', function (event) {
    var cell = event.target.closest('td[aria-label]');
    if (cell) {
      show(cell);
    }
  });
  table.addEventListener('focusin', function (event) {
    var cell = event.target.closest('td[aria-label]');
    if (cell) {
      show(cell);
    }
  });
  table.addEventListener('keydown', function (event) {
    var cell = event.target.closest('td[aria-label]');
    if (!cell) {
      return;
    }
    var r = cell.parentElement.sectionRowIndex;
    var c = rows[r].indexOf(cell);
    var moves = {ArrowRight: [0, 1], ArrowLeft: [0, -1], ArrowDown: [1, 0], ArrowUp: [-1, 0], Home: [0, -99], End: [0, 99]};
    var move = moves[event.key];
    if (!move) {
      return;
    }
    event.preventDefault();
    var nr = Math.max(0, Math.min(rows.length - 1, r + move[0]));
    var nc = Math.max(0, Math.min(rows[nr].length - 1, c + move[1]));
    cell.tabIndex = -1;
    rows[nr][nc].tabIndex = 0;
    rows[nr][nc].focus();
  });
}());
