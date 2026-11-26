/**
 * The availability-aware range calendar.
 *
 * Desktop only, by design: below the map's 900px breakpoint the native date
 * inputs stay exactly as they were, because a platform date sheet beats any
 * JS calendar on touch. Framework-free like the rest of the guest bundle,
 * themed entirely through the map's --cmr-* tokens so Light/Auto/Dark and the
 * operator's brand accent apply with no extra work.
 *
 * WHAT IT PROMISES. Per-night marina-level counts can never prove that ONE
 * berth is free across a whole range, so the calendar hard-blocks only what
 * is definitely impossible — spanning a night with nothing left, or one no
 * rate rule covers — and otherwise offers hints. BookingService stays the
 * only authority; a pick that survives here can still be refused there, and
 * the map's existing error surfaces already say so.
 *
 * Month and weekday names come from Intl, never the translation catalog.
 */

export interface CalendarNight {
  free: Record<string, number>;
  closed?: Record<string, boolean>;
  noArrive?: Record<string, boolean>;
  minStay?: Record<string, number>;
}

export interface CalendarPayload {
  from: string;
  months: number;
  types: Array<{ id: number; slug: string }>;
  nights: Record<string, CalendarNight>;
}

export interface CalendarOptions {
  root: HTMLElement;
  anchor: HTMLElement;
  locale: string;
  weekStart: number;
  months: number;
  t: (key: string) => string;
  /** Resolves to null when the window cannot be loaded — hints simply go quiet. */
  load: (from: string, months: number) => Promise<CalendarPayload | null>;
  /** Active type filter: a berth-type slug, or 'all'. */
  activeType: () => string;
  onPick: (arrival: string, departure: string) => void;
}

/** Per-night verdict for the types the guest is actually shopping. */
interface NightState {
  known: boolean;
  sellable: boolean;
  canArrive: boolean;
  minStay: number;
  free: number;
}

const LOW_AVAILABILITY = 2;

function esc(value: string): string {
  return value.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string);
}

export function iso(date: Date): string {
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${date.getFullYear()}-${month}-${day}`;
}

/** Local-noon Date for an ISO day — never UTC, so no off-by-one at the date line. */
export function toDate(day: string): Date {
  const [y, m, d] = day.split('-').map((part) => parseInt(part, 10));
  return new Date(y, m - 1, d, 12, 0, 0, 0);
}

export function addDays(day: string, count: number): string {
  const date = toDate(day);
  date.setDate(date.getDate() + count);
  return iso(date);
}

export function nightsBetween(from: string, to: string): number {
  return Math.round((toDate(to).getTime() - toDate(from).getTime()) / 86400000);
}

export function firstOfMonth(day: string): string {
  return day.slice(0, 8) + '01';
}

function shiftMonths(day: string, count: number): string {
  const date = toDate(firstOfMonth(day));
  date.setMonth(date.getMonth() + count);
  return iso(date);
}

export class RangeCalendar {
  private readonly o: CalendarOptions;
  private el: HTMLElement | null = null;
  private nights: Record<string, CalendarNight> = {};
  private typeIds: Record<string, number> = {};
  private loaded = new Set<string>();
  private view: string;
  private editing: 'arrival' | 'departure' = 'arrival';
  private pendingArrival = '';
  private arrival: string;
  private departure: string;
  private focusDay: string;
  private returnFocus: HTMLElement | null = null;
  private readonly today = iso(new Date());

  constructor(options: CalendarOptions, arrival: string, departure: string) {
    this.o = options;
    this.arrival = arrival;
    this.departure = departure;
    this.view = firstOfMonth(arrival);
    this.focusDay = arrival;
  }

  get isOpen(): boolean {
    return this.el !== null;
  }

  setRange(arrival: string, departure: string): void {
    this.arrival = arrival;
    this.departure = departure;
  }

  /** Availability changes under us when a hold is taken — drop the cache. */
  invalidate(): void {
    this.nights = {};
    this.loaded.clear();
    if (this.el) void this.ensureWindow();
  }

  open(editing: 'arrival' | 'departure', returnFocus: HTMLElement): void {
    this.editing = editing;
    this.returnFocus = returnFocus;
    this.pendingArrival = '';
    this.focusDay = editing === 'departure' && this.departure ? this.departure : this.arrival;
    this.view = firstOfMonth(this.focusDay);
    if (this.el) {
      this.render();
      return;
    }

    const host = document.createElement('div');
    host.className = 'cmr-cal';
    host.setAttribute('role', 'dialog');
    host.setAttribute('aria-modal', 'false');
    host.setAttribute('aria-label', this.o.t('Choose your dates'));
    this.o.anchor.appendChild(host);
    this.el = host;

    document.addEventListener('pointerdown', this.onOutside, true);
    this.render();
    void this.ensureWindow();
    this.focusCell();
  }

  close(restoreFocus = true): void {
    if (!this.el) return;
    document.removeEventListener('pointerdown', this.onOutside, true);
    this.el.remove();
    this.el = null;
    this.pendingArrival = '';
    if (restoreFocus) this.returnFocus?.focus();
  }

  private onOutside = (event: PointerEvent): void => {
    const target = event.target as Node | null;
    if (!this.el || !target) return;
    if (this.el.contains(target) || this.o.anchor.contains(target)) return;
    this.close(false);
  };

  /** Loads every month the current view shows, once each. */
  private async ensureWindow(): Promise<void> {
    const key = `${this.view}|${this.o.months}`;
    if (this.loaded.has(key)) return;
    this.loaded.add(key);

    const payload = await this.o.load(this.view, this.o.months);
    if (!payload) {
      // Fail soft: the calendar still picks dates, just without hints.
      this.loaded.delete(key);
      return;
    }
    for (const type of payload.types) this.typeIds[type.slug] = type.id;
    Object.assign(this.nights, payload.nights);
    if (this.el) this.render();
  }

  // ── availability reasoning ────────────────────────────────────────────

  /** Type ids the active filter is shopping; empty means every type. */
  private shoppedTypes(): number[] {
    const slug = this.o.activeType();
    if (slug && slug !== 'all' && this.typeIds[slug] !== undefined) return [this.typeIds[slug]];
    return Object.values(this.typeIds);
  }

  /**
   * A night is sellable when ANY shopped type can still sell it. Under "All"
   * that deliberately under-blocks: the map remains the precise instrument,
   * and the calendar must never hide a night a guest could actually book.
   */
  private stateOf(day: string): NightState {
    const night = this.nights[day];
    const ids = this.shoppedTypes();
    if (!night || ids.length === 0) {
      return { known: false, sellable: true, canArrive: true, minStay: 1, free: 0 };
    }

    let sellable = false;
    let canArrive = false;
    let free = 0;
    let minStay = 0;

    for (const id of ids) {
      const key = String(id);
      if (night.closed?.[key]) continue;
      const left = night.free[key] ?? 0;
      if (left <= 0) continue;

      sellable = true;
      free += left;
      const min = night.minStay?.[key] ?? 1;
      if (minStay === 0 || min < minStay) minStay = min;
      if (!night.noArrive?.[key]) canArrive = true;
    }

    return { known: true, sellable, canArrive, minStay: minStay || 1, free };
  }

  /** True when every night in [from, to) can be sold. */
  private spanSellable(from: string, to: string): boolean {
    for (let day = from; day < to; day = addDays(day, 1)) {
      if (!this.stateOf(day).sellable) return false;
    }
    return true;
  }

  private selectableAsArrival(day: string): boolean {
    if (day < this.today) return false;
    const state = this.stateOf(day);
    return state.sellable && state.canArrive;
  }

  private selectableAsDeparture(day: string, arrival: string): boolean {
    if (day <= arrival) return false;
    // The departure DAY may itself be sold out — the guest leaves that morning.
    if (!this.spanSellable(arrival, day)) return false;
    return nightsBetween(arrival, day) >= this.stateOf(arrival).minStay;
  }

  private isSelectable(day: string): boolean {
    return this.pendingArrival ? this.selectableAsDeparture(day, this.pendingArrival) : this.selectableAsArrival(day);
  }

  // ── rendering ─────────────────────────────────────────────────────────

  private render(): void {
    if (!this.el) return;
    // Availability arrives after the first paint and re-renders the grid;
    // without this the cell the keyboard was on is destroyed and focus falls
    // back to the document, stranding keyboard users the moment they open.
    const hadFocus = this.el.contains(document.activeElement);
    const months: string[] = [];
    for (let i = 0; i < this.o.months; i++) months.push(this.renderMonth(shiftMonths(this.view, i)));

    const t = this.o.t;
    this.el.innerHTML = `
      <div class="cmr-cal-head">
        <button type="button" class="cmr-cal-nav" data-cal="prev" aria-label="${esc(t('Previous month'))}">&#8249;</button>
        <button type="button" class="cmr-cal-nav" data-cal="next" aria-label="${esc(t('Next month'))}">&#8250;</button>
      </div>
      <div class="cmr-cal-months">${months.join('')}</div>
      <div class="cmr-cal-foot">
        <ul class="cmr-cal-key">
          <li><i class="cmr-k-out"></i>${esc(t('Sold out'))}</li>
          <li><i class="cmr-k-closed"></i>${esc(t('Closed'))}</li>
          <li><i class="cmr-k-low"></i>${esc(t('Only a few left'))}</li>
        </ul>
        <button type="button" class="cmr-cal-clear" data-cal="clear">${esc(t('Clear dates'))}</button>
      </div>
      <p class="cmr-cal-live" role="status" aria-live="polite">${esc(this.liveMessage())}</p>`;

    this.el.querySelector('[data-cal="prev"]')?.addEventListener('click', () => this.moveView(-1));
    this.el.querySelector('[data-cal="next"]')?.addEventListener('click', () => this.moveView(1));
    this.el.querySelector('[data-cal="clear"]')?.addEventListener('click', () => {
      this.pendingArrival = '';
      this.render();
    });

    this.el.querySelectorAll<HTMLElement>('[data-day]').forEach((cell) => {
      cell.addEventListener('click', () => this.pick(cell.dataset.day ?? ''));
      cell.addEventListener('pointerenter', () => this.hover(cell.dataset.day ?? ''));
    });
    this.el.addEventListener('keydown', this.onKeyDown);
    if (hadFocus) this.focusCell();
  }

  private renderMonth(monthStart: string): string {
    const first = toDate(monthStart);
    const label = new Intl.DateTimeFormat(this.o.locale, { month: 'long', year: 'numeric' }).format(first);
    const dayNames = new Intl.DateTimeFormat(this.o.locale, { weekday: 'short' });
    const longDate = new Intl.DateTimeFormat(this.o.locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

    let heads = '';
    for (let i = 0; i < 7; i++) {
      const sample = new Date(2024, 0, 7 + ((this.o.weekStart + i) % 7), 12);
      heads += `<th scope="col" abbr="${esc(dayNames.format(sample))}">${esc(dayNames.format(sample).slice(0, 2))}</th>`;
    }

    const monthIndex = first.getMonth();
    const lead = (first.getDay() - this.o.weekStart + 7) % 7;
    const cursor = toDate(monthStart);
    cursor.setDate(cursor.getDate() - lead);

    let body = '';
    for (let week = 0; week < 6; week++) {
      let row = '';
      let used = false;
      for (let i = 0; i < 7; i++) {
        const day = iso(cursor);
        if (cursor.getMonth() === monthIndex) {
          used = true;
          row += this.renderCell(day, longDate);
        } else {
          row += '<td class="cmr-cal-pad"></td>';
        }
        cursor.setDate(cursor.getDate() + 1);
      }
      if (used) body += `<tr>${row}</tr>`;
    }

    return `<table class="cmr-cal-month" role="grid" aria-label="${esc(label)}">
      <caption>${esc(label)}</caption>
      <thead><tr>${heads}</tr></thead>
      <tbody>${body}</tbody></table>`;
  }

  private renderCell(day: string, longDate: Intl.DateTimeFormat): string {
    const state = this.stateOf(day);
    const past = day < this.today;
    const selectable = !past && this.isSelectable(day);
    const classes = ['cmr-cal-day'];
    const notes: string[] = [];

    if (past) {
      classes.push('cmr-past');
    } else if (state.known && !state.sellable) {
      const closed = this.shoppedTypes().every((id) => this.nights[day]?.closed?.[String(id)]);
      classes.push(closed ? 'cmr-closed' : 'cmr-out');
      notes.push(closed ? this.o.t('Closed') : this.o.t('Sold out'));
    } else if (state.known && !this.pendingArrival && !state.canArrive) {
      classes.push('cmr-noarrive');
      notes.push(this.o.t('Arrivals are not possible on this day'));
    } else if (state.known && state.free > 0 && state.free <= LOW_AVAILABILITY) {
      classes.push('cmr-low');
      notes.push(this.o.t('Only %s left').replace('%s', String(state.free)));
    }

    if (!selectable && !past) classes.push('cmr-blocked');
    if (day === this.today) classes.push('cmr-today');

    const start = this.pendingArrival || this.arrival;
    const end = this.pendingArrival ? '' : this.departure;
    if (day === start) classes.push('cmr-start');
    if (end && day === end) classes.push('cmr-end');
    if (end && day > start && day < end) classes.push('cmr-inrange');

    if (this.pendingArrival && selectable) {
      const min = this.stateOf(this.pendingArrival).minStay;
      if (min > 1 && nightsBetween(this.pendingArrival, day) === min) {
        notes.push(this.o.t('Minimum stay of %s nights').replace('%s', String(min)));
      }
    }

    const label = longDate.format(toDate(day)) + (notes.length ? ` — ${notes.join(' — ')}` : '');
    const selected = day === start || (end !== '' && day === end);

    return `<td role="gridcell" class="${classes.join(' ')}" data-day="${day}"
      tabindex="${day === this.focusDay ? '0' : '-1'}"
      aria-label="${esc(label)}"
      aria-selected="${selected ? 'true' : 'false'}"
      ${selectable ? '' : 'aria-disabled="true"'}><span>${toDate(day).getDate()}</span></td>`;
  }

  private liveMessage(): string {
    if (this.pendingArrival) {
      const pretty = new Intl.DateTimeFormat(this.o.locale, { weekday: 'short', day: 'numeric', month: 'short' }).format(toDate(this.pendingArrival));
      return this.o.t('Arrival %s. Choose your departure.').replace('%s', pretty);
    }
    const nights = nightsBetween(this.arrival, this.departure);
    return this.o.t('%s nights selected').replace('%s', String(nights));
  }

  // ── interaction ───────────────────────────────────────────────────────

  private moveView(delta: number): void {
    this.view = shiftMonths(this.view, delta);
    this.render();
    void this.ensureWindow();
  }

  private hover(day: string): void {
    if (!this.pendingArrival || !day || !this.el) return;
    const from = this.pendingArrival;
    this.el.querySelectorAll<HTMLElement>('[data-day]').forEach((cell) => {
      const value = cell.dataset.day ?? '';
      cell.classList.toggle('cmr-inrange', value > from && value <= day && this.isSelectable(day));
    });
  }

  private pick(day: string): void {
    if (!day || !this.isSelectable(day)) return;

    if (!this.pendingArrival) {
      // Editing the departure alone keeps the existing arrival when possible.
      if (this.editing === 'departure' && this.selectableAsDeparture(day, this.arrival)) {
        this.commit(this.arrival, day);
        return;
      }
      this.pendingArrival = day;
      this.focusDay = day;
      this.render();
      this.focusCell();
      return;
    }

    this.commit(this.pendingArrival, day);
  }

  private commit(arrival: string, departure: string): void {
    this.arrival = arrival;
    this.departure = departure;
    this.pendingArrival = '';
    this.o.onPick(arrival, departure);
    this.close();
  }

  private focusCell(): void {
    this.el?.querySelector<HTMLElement>(`[data-day="${this.focusDay}"]`)?.focus();
  }

  /** Brings a day into view, then focuses it — arrows may cross months. */
  private moveFocus(days: number): void {
    const next = addDays(this.focusDay, days);
    this.focusDay = next;
    const lastVisible = shiftMonths(this.view, this.o.months - 1);
    if (next < this.view || next.slice(0, 7) > lastVisible.slice(0, 7)) {
      this.view = firstOfMonth(next < this.view ? next : shiftMonths(next, -(this.o.months - 1)));
      void this.ensureWindow();
    }
    this.render();
    this.focusCell();
  }

  private onKeyDown = (event: KeyboardEvent): void => {
    const keys = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown', 'Enter', ' ', 'Escape'];
    if (!keys.includes(event.key)) return;

    if (event.key === 'Escape') {
      event.preventDefault();
      this.close();
      return;
    }
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      this.pick(this.focusDay);
      return;
    }

    event.preventDefault();
    const weekStartOffset = (toDate(this.focusDay).getDay() - this.o.weekStart + 7) % 7;
    switch (event.key) {
      case 'ArrowLeft':
        this.moveFocus(-1);
        break;
      case 'ArrowRight':
        this.moveFocus(1);
        break;
      case 'ArrowUp':
        this.moveFocus(-7);
        break;
      case 'ArrowDown':
        this.moveFocus(7);
        break;
      case 'Home':
        this.moveFocus(-weekStartOffset);
        break;
      case 'End':
        this.moveFocus(6 - weekStartOffset);
        break;
      case 'PageUp':
        this.jumpMonths(event.shiftKey ? -12 : -1);
        break;
      case 'PageDown':
        this.jumpMonths(event.shiftKey ? 12 : 1);
        break;
    }
  };

  private jumpMonths(delta: number): void {
    const target = toDate(this.focusDay);
    const day = target.getDate();
    target.setDate(1);
    target.setMonth(target.getMonth() + delta);
    const lastDay = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();
    target.setDate(Math.min(day, lastDay));
    this.focusDay = iso(target);
    this.view = firstOfMonth(this.focusDay);
    this.render();
    void this.ensureWindow();
    this.focusCell();
  }
}
