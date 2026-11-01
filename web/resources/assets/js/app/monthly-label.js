'use strict';

import { __ } from '../base/translate';

/**
 * « On the 5th of every month at 09:00 » (trou n°11). A quarter is a calendar one: day N of January, April,
 * July and October; day 0, its last day (March, June, September, December). Empty for the other rhythms.
 */
export function monthlyLabel(every, monthDay, time) {
  const day = Number(monthDay || 0);
  if (every === 'month') {
    return (day === 0 ? __('On the last day of every month at :time') : __('On the :day of every month at :time'))
      .replace(':day', day).replace(':time', time || '');
  }
  if (every === 'quarter') {
    return (day === 0 ? __('On the last day of every quarter at :time') : __('On the :day of January, April, July and October at :time'))
      .replace(':day', day).replace(':time', time || '');
  }
  return '';
}

/** The days a monthly rhythm can fall on: 1 to 28, then the month's last. */
export function monthDayOptions() {
  return [...Array.from({ length: 28 }, (_, index) => ({ value: index + 1, label: String(index + 1) })),
    { value: 0, label: __('Last day') }];
}
