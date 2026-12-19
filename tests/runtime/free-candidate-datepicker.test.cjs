'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { activateDatepickerDay } = require('./free-candidate-browser-journey.cjs');

const target = 2027 * 12;
function fixture({redraw = null, count = 1, enabled = true, wrongDay = false,
                  slotOnFirstClick = false, wrongMonth = false} = {}) {
  const trace = [];
  let active = target;
  let clicks = 0;
  let slotVisible = false;
  const calendar = {
    locator(selector) {
      if (selector === '.ui-datepicker-next' || selector === '.ui-datepicker-prev') {
        return {async click() {
          trace.push(selector);
          active += selector.endsWith('next') ? 1 : -1;
        }};
      }
      if (selector === 'td[data-month][data-year]:not(.ui-datepicker-other-month)') {
        return {async evaluateAll(evaluate) {
          return evaluate([{dataset: {year: Math.floor(active / 12), month: active % 12}}]);
        }};
      }
      return {first() { return {async waitFor() {
        assert.match(selector, new RegExp('data-month="' + active % 12 + '"'));
        assert.match(selector, new RegExp('data-year="' + Math.floor(active / 12) + '"'));
      }}; }};
    },
  };
  const day = {
    async count() { return active === target && !wrongDay ? count : 0; },
    async isEnabled() { return enabled; },
    async waitFor() { if (!(await this.count())) throw Error('original day absent'); },
    async click() {
      assert.equal(active, target);
      clicks++;
      trace.push('original offered day');
      if (clicks === 1 && redraw !== null) {
        active = wrongMonth ? target + 4 : redraw;
        slotVisible = slotOnFirstClick;
        throw Error('locator.click: Timeout 10000ms exceeded');
      }
      slotVisible = true;
    },
  };
  return {calendar, day, slot: {async isVisible() { return slotVisible; }}, trace};
}

for (const [offset, direction] of [[-1, '.ui-datepicker-next'], [1, '.ui-datepicker-prev']]) {
  test('redraw reopens rendered adjacent month and clicks same day: ' + direction, async () => {
    const {calendar, day, slot, trace} = fixture({redraw: target + offset});
    await activateDatepickerDay(calendar, day, slot, target);
    assert.deepEqual(trace, ['original offered day', direction, 'original offered day']);
  });
}

test('already-selected exact slot avoids another click', async () => {
  const {calendar, day, slot, trace} = fixture({redraw: target - 1, slotOnFirstClick: true});
  await activateDatepickerDay(calendar, day, slot, target);
  assert.deepEqual(trace, ['original offered day']);
});

for (const [name, options, message] of [
  ['wrong date', {wrongDay: true}, /original day absent/],
  ['duplicate date', {count: 2}, /one enabled original offered day/],
  ['disabled date', {enabled: false}, /one enabled original offered day/],
  ['unexpected month', {redraw: target - 1, wrongMonth: true}, /restore the original offered datepicker month/],
]) {
  test(name + ' is not accepted', async () => {
    const {calendar, day, slot, trace} = fixture(options);
    await assert.rejects(activateDatepickerDay(calendar, day, slot, target), message);
    assert.ok(trace.filter(item => item === 'original offered day').length <= 1);
  });
}
