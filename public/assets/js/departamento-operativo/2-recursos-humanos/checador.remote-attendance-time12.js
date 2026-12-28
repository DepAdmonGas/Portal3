(function (window) {
  'use strict';

  const parse24 = (value) => {
    const match = String(value || '').match(/^([01]\d|2[0-3]):([0-5]\d)$/);
    return match ? { hour: Number(match[1]), minute: Number(match[2]) } : null;
  };

  const to24 = (hourValue, minuteValue, periodValue) => {
    const hourText = String(hourValue || '').trim();
    const minuteText = String(minuteValue || '').trim();
    const period = String(periodValue || '').toUpperCase();
    if (!/^\d{1,2}$/.test(hourText) || !/^\d{1,2}$/.test(minuteText)) return '';
    const hour12 = Number(hourText);
    const minute = Number(minuteText);
    if (hour12 < 1 || hour12 > 12 || minute < 0 || minute > 59 || !['AM', 'PM'].includes(period)) return '';
    const hour24 = (hour12 % 12) + (period === 'PM' ? 12 : 0);
    return `${String(hour24).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
  };

  const from24 = (value) => {
    const parsed = parse24(value);
    if (!parsed) return null;
    const period = parsed.hour >= 12 ? 'PM' : 'AM';
    const hour12 = parsed.hour % 12 || 12;
    return {
      hour: String(hour12).padStart(2, '0'),
      minute: String(parsed.minute).padStart(2, '0'),
      period
    };
  };

  const format24 = (value) => {
    const parts = from24(value);
    return parts ? `${parts.hour}:${parts.minute} ${parts.period}` : '';
  };

  window.ChecadorRemoteTime12 = Object.freeze({ parse24, to24, from24, format24 });
})(window);
