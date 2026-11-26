import './map.css';
import { RangeCalendar, addDays, firstOfMonth, toDate, type CalendarNight, type CalendarPayload } from './calendar';

/**
 * The guest marina map — a faithful production port of the sibling plugin’s
 * interaction prototype, with mock data swapped for the REST payload.
 *
 * The prototype's non-negotiables, all kept:
 *  - every berth is a focusable, labelled control (Tab moves, Enter selects)
 *  - view state lives in the URL hash; reload/back reproduce the view
 *  - ONE availability request per dates/party change returning
 *    {berth_id: state}; type/attribute filters recolour client-side
 *  - selection pans the minimum distance, zoom untouched and capped
 *  - the detail panel docks beside the canvas, never over it
 *  - state is encoded in FORM, not only colour (hatching, dashed outline)
 *  - the legend is always visible; the list view is an equal peer
 *  - touch targets are 44px minimum; prefers-reduced-motion respected (CSS)
 *
 * "Add to trip" takes a real 15-minute hold via POST /holds under a
 * per-browser session key, so a berth in one guest's trip renders hatched
 * for everyone else. Checkout itself lands with the payments phase.
 */

interface Boot {
  restUrl: string;
  propertyId: number;
  /** What lengths are shown and typed in; the API and this.s are always metres. */
  lengthUnit?: 'm' | 'ft';
  i18n?: Record<string, string>;
  dateLocale?: string;
  weekStart?: number;
  /** Display options from the block / shortcode (MapShortcode::options). */
  ui?: Partial<MapUi>;
}

interface MapUi {
  /** Which view the map opens in. */
  view: 'map' | 'list';
  /** false = list-only: no plan, berth details open full-width. */
  map: boolean;
  filters: boolean;
  vessel: boolean;
}

interface Shape {
  x: number;
  y: number;
  w: number;
  h: number;
  rot: number;
}

interface Berth {
  id: number;
  code: string;
  berthTypeId: number;
  typeName: string;
  typeSlug: string;
  status: string;
  sleeps: number;
  maxVesselLength: number | null;
  maxBeam: number | null;
  depth: number | null;
  amps: number | null;
  hookups: string[];
  orientation: string;
  petsOk: boolean;
  isAccessible: boolean;
  shape: Shape | null;
}

interface TouristTax {
  label: string;
  amount: number;
  includedInTotal: boolean;
}

interface Pricing {
  total?: number;
  perNight?: number;
  nights?: number;
  currency?: string;
  tax?: { rate: number; mode: string; amount: number } | null;
  touristTax?: TouristTax | null;
  /** What the price was measured on; null on a flat plan with no boat given. */
  length?: { basis: 'flat' | 'per_length'; unit: 'm' | 'ft'; chargeable: number; units: number; boat: number | null; berth: number | null; multihullPct: number; surcharge: number } | null;
  unavailable?: string;
  message?: string;
}

interface TypePhoto {
  url: string;
  alt: string;
}

interface Payload {
  property: { id: number; name: string; currency: string; berthLabel: string };
  config: { width: number; height: number; background: string | null };
  berthTypes: Array<{ id: number; name: string; slug: string; sleeps: number; color?: string; photos?: TypePhoto[]; bookingMode?: 'berth' | 'type' }>;
  berths: Berth[];
  states: Record<string, string> | null;
  pricing: Record<string, Pricing> | null;
  /** Berths priced by their own length (a plan that bills the berth). */
  berthPricing?: Record<string, Pricing>;
  checkout: { methods: string[]; formToken: string; fields?: CheckoutFields; labels?: Record<string, string> } | null;
  extras?: Extra[];
}

type FieldMode = 'off' | 'optional' | 'required';

/** The operator's checkout form (Settings → Checkout form). */
interface CheckoutFields {
  phone: FieldMode;
  vehicle: FieldMode;
  arrivalTime: FieldMode;
  notes: FieldMode;
  terms: 'off' | 'required';
  termsUrl: string;
}

interface Extra {
  id: number;
  name: string;
  pricingMode: 'per_stay' | 'per_night' | 'per_person' | 'per_person_night';
  price: number;
  stock: number | null;
  /** Free on every night of the chosen dates; null = unlimited. */
  left: number | null;
  /** {berthTypeId: max per booking | null}, or null = every type. */
  berthTypes: Record<string, number | null> | null;
}

/** The slice of POST /quotes the checkout re-prices extras with. */
interface ExtrasQuote {
  total: number;
  currency: string;
  extras: Array<{ id: number; name: string; quantity: number; total: number }>;
}

interface CheckoutResult {
  ref: string;
  status: string;
  method: string;
  total: number;
  currency: string;
}

type Status = 'available' | 'selected' | 'in_trip' | 'held' | 'blocked' | 'occupied' | 'nofit' | 'filtered';

interface ViewState {
  arrival: string;
  departure: string;
  adults: number;
  children: number;
  vessel: number; // overall length, metres; 0 = not given
  beam: number;
  draft: number;
  hull: '' | 'sail' | 'motor' | 'multihull';
  type: string; // 'all' or type slug
  attrs: Record<string, boolean>;
  view: 'map' | 'list' | 'checkout';
  sel: number;
  zoom: number;
  tx: number;
  ty: number;
}

const MINZ = 0.85;
const MAXZ = 1.9;
const SVG_NS = 'http://www.w3.org/2000/svg';

function isoPlus(days: number): string {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return d.toISOString().slice(0, 10);
}

function money(amount: number, currency: string): string {
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(amount);
  } catch {
    return `${currency} ${amount.toFixed(2)}`;
  }
}

/**
 * Translate a guest-facing string. The ENGLISH SOURCE is the key; the
 * shortcode ships the table from PHP gettext, so translators work one
 * catalog and this bundle never carries its own. Unknown key = English.
 */
let I18N: Record<string, string> = {};
function t(text: string): string {
  return I18N[text] ?? text;
}

function esc(text: string): string {
  const div = document.createElement('div');
  div.textContent = text;
  return div.innerHTML;
}

function sessionKey(): string {
  const KEY = 'cmrMapSession';
  let key = '';
  try {
    key = window.localStorage.getItem(KEY) ?? '';
  } catch {
    /* storage blocked */
  }
  if (!key) {
    key = 'cmr-' + Math.random().toString(36).slice(2) + Date.now().toString(36);
    try {
      window.localStorage.setItem(KEY, key);
    } catch {
      /* storage blocked */
    }
  }
  return key;
}

class MarinaMapApp {
  private readonly root: HTMLElement;
  private readonly boot: Boot;
  private readonly session = sessionKey();
  private payload: Payload | null = null;
  private cart: number[] = [];
  /** "berthId:extraId" → quantity chosen at checkout; per-person extras store 1. */
  private extras: Record<string, number> = {};
  private extrasQuoteSeq = 0;
  /**
   * Book-by-type: true when the selection came from a type row in the list
   * (the guest has no preferred berth), false when they clicked a berth on
   * the map (that berth is their preference).
   */
  private anyOfType = false;
  private calendar: RangeCalendar | null = null;
  private stripCache = new Map<number, Record<string, CalendarNight>>();
  private photoIdx = 0;
  private nodes = new Map<number, { g: SVGGElement; rect: SVGRectElement; label: SVGTextElement }>();
  private vp: SVGGElement | null = null;
  private svg: SVGSVGElement | null = null;
  private s: ViewState = {
    arrival: isoPlus(7),
    departure: isoPlus(10),
    adults: 2,
    children: 0,
    vessel: 0,
    beam: 0,
    draft: 0,
    hull: '',
    type: 'all',
    attrs: {},
    view: 'map',
    sel: 0,
    zoom: 1,
    tx: 0,
    ty: 0,
  };

  /**
   * Whether this map may write to the address bar.
   *
   * False until somebody actually uses the map. The fragment belongs to the
   * PAGE, and the map is often only one section of it — on a marketing page it
   * sits below the nav anchors, so claiming the fragment on load overwrites
   * the #pricing or #demo the visitor arrived with and breaks every in-page
   * link. Reading a shared link's dates on load is right; announcing the
   * default dates nobody asked for is not.
   */
  private urlOwned = false;

  private readonly ui: MapUi;

  constructor(root: HTMLElement, boot: Boot) {
    this.root = root;
    this.boot = boot;
    this.ui = { view: 'map', map: true, filters: true, vessel: true, ...boot.ui };
    if (!this.ui.map) this.ui.view = 'list';
    this.s.view = this.ui.view;
    this.readURL();
    // A shared link cannot bring back what this map hides.
    if (!this.ui.map && this.s.view === 'map' && !this.s.sel) this.s.view = 'list';
    if (!this.ui.vessel) {
      this.s.vessel = 0;
      this.s.beam = 0;
      this.s.draft = 0;
      this.s.hull = '';
    }
    this.watchForUse();
    this.skeleton();
    void this.refetch().then(() => this.restoreTrip());
  }

  /**
   * One capture-phase listener per gesture type, on the map's own root.
   *
   * Deliberately not a flag set inside each handler: there are a dozen
   * controls and more will be added, and the one whose flag is forgotten is
   * the one that silently stops updating the URL. A real gesture inside the
   * map is exactly the condition, it cannot be fired by rendering, and it
   * stays correct for controls that do not exist yet.
   */
  private watchForUse(): void {
    const claim = () => {
      this.urlOwned = true;
    };
    for (const type of ['pointerdown', 'keydown', 'change', 'input'] as const) {
      this.root.addEventListener(type, claim, { capture: true, passive: true });
    }
  }

  // ── REST ────────────────────────────────────────────────────────────────

  private async api<T>(method: string, path: string, body?: unknown): Promise<T> {
    let url = this.boot.restUrl + path;
    const response = await fetch(url, {
      method,
      headers: body !== undefined ? { 'Content-Type': 'application/json' } : undefined,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    const data: unknown = await response.json().catch(() => null);
    if (!response.ok) {
      const err = (data ?? {}) as { message?: string };
      throw new Error(err.message ?? `Request failed (${response.status})`);
    }
    return data as T;
  }

  /** The single availability+pricing request per dates/party change. */
  private async refetch(): Promise<void> {
    const query = new URLSearchParams({
      property_id: String(this.boot.propertyId),
      arrival: this.s.arrival,
      departure: this.s.departure,
      adults: String(this.s.adults),
      children: String(this.s.children),
      session_key: this.session,
    });
    for (const [key, value] of Object.entries(this.boatParams())) query.set(key, String(value));
    try {
      this.payload = await this.api<Payload>('GET', `marina-map?${query.toString()}`);
      this.showError('');
    } catch (e) {
      this.showError(e instanceof Error ? e.message : String(e));
      return;
    }
    this.buildFilters();
    this.buildCanvas();
    this.paint();
    this.setTitle();
    this.renderTripBar();
    // Party or dates changed under an open checkout: re-price in place,
    // keeping whatever the guest has typed.
    if (this.s.view === 'checkout') void this.refreshCheckout();
  }

  // ── state derivation ────────────────────────────────────────────────────

  private nights(): number {
    const a = new Date(this.s.arrival + 'T00:00:00Z').getTime();
    const b = new Date(this.s.departure + 'T00:00:00Z').getTime();
    return Math.max(0, Math.round((b - a) / 86400000));
  }

  private passesFilters(p: Berth): boolean {
    if (this.s.type !== 'all' && p.typeSlug !== this.s.type) return false;
    const a = this.s.attrs;
    if (a.accessible && !p.isAccessible) return false;
    if (a.amp32 && (p.amps ?? 0) < 32) return false;
    if (a.water && !p.hookups.includes('water')) return false;
    if (a.sewer && !p.hookups.includes('sewer')) return false;
    return true;
  }

  /**
   * Which dimension keeps the guest's boat out of a berth, or null. Mirrors
   * Domain\Vessel\Vessel::misfit: a limit the marina left empty is no limit,
   * a dimension the guest left empty is not judged. The server decides again
   * at hold and at booking; this only paints the map.
   */
  private misfitOf(p: Berth): 'length' | 'beam' | 'draft' | null {
    const over = (boat: number, limit: number | null): boolean =>
      boat > 0 && limit !== null && limit > 0 && Math.round(boat * 100) > Math.round(limit * 100);
    if (over(this.s.vessel, p.maxVesselLength)) return 'length';
    if (over(this.s.beam, p.maxBeam)) return 'beam';
    if (over(this.s.draft, p.depth)) return 'draft';
    return null;
  }

  private fits(p: Berth): boolean {
    return this.misfitOf(p) === null;
  }

  /** The boat as the API takes it; empty when the guest gave no dimension. */
  private boatParams(): Record<string, number | string> {
    const params: Record<string, number | string> = {};
    if (this.s.vessel) params.vessel_length = this.s.vessel;
    if (this.s.beam) params.vessel_beam = this.s.beam;
    if (this.s.draft) params.vessel_draft = this.s.draft;
    if (this.s.hull) params.vessel_type = this.s.hull;
    return params;
  }

  private boatTimer = 0;

  /*
   * Metres in state, in the URL and on the wire; the marina's unit on screen.
   * The twin of includes/Support/Length.php: feet to ONE decimal, so a typed
   * 40 ft (kept as 12.19 m) reads back as 40.
   */
  private get feet(): boolean {
    return this.boot.lengthUnit === 'ft';
  }

  private shown(metres: number): number {
    return this.feet ? Math.round((metres / 0.3048) * 10) / 10 : Math.round(metres * 100) / 100;
  }

  private metres(typed: string): number {
    const value = parseFloat(typed) || 0;
    return Math.round((this.feet ? value * 0.3048 : value) * 100) / 100;
  }

  /**
   * What a berth offers, in a skipper's words. The stored keys are the
   * sibling plugin's (electric, water, sewer…); only the names differ.
   */
  private serviceLabel(key: string): string {
    const names: Record<string, string> = { electric: 'Shore power', water: 'Water', sewer: 'Pump-out', cable: 'Cable TV', wifi: 'Wi-Fi' };
    return t(names[key] ?? key);
  }

  /** A translated string that names the unit: the metre key, or its foot twin. */
  private tl(key: string): string {
    return t(this.feet ? key.replace('(m)', '(ft)').replace('%s m', '%s ft') : key);
  }

  /**
   * The boat changed. Fit repaints at once from what is already loaded; the
   * prices are the server's, so they are fetched again once typing pauses.
   */
  private boatChanged(): void {
    this.paint();
    this.writeURL();
    window.clearTimeout(this.boatTimer);
    this.boatTimer = window.setTimeout(() => void this.refetch(), 450);
  }

  /** "12 m long · 4.2 m beam · 2.5 m deep", only the limits the marina set. */
  private limitsText(p: Berth): string {
    const parts: string[] = [];
    if (p.maxVesselLength) parts.push(this.tl('%s m long').replace('%s', String(this.shown(p.maxVesselLength))));
    if (p.maxBeam) parts.push(this.tl('%s m beam').replace('%s', String(this.shown(p.maxBeam))));
    if (p.depth) parts.push(this.tl('%s m deep').replace('%s', String(this.shown(p.depth))));
    return parts.join(' · ');
  }

  private statusOf(p: Berth): Status {
    if (!this.passesFilters(p)) return 'filtered';
    if (this.cart.includes(p.id)) return 'in_trip';
    const server = this.payload?.states?.[String(p.id)] ?? 'available';
    if (server === 'blocked' || server === 'occupied' || server === 'held') return server;
    if (server === 'wont_fit' || !this.fits(p)) return 'nofit';
    if (this.s.sel === p.id) return 'selected';
    return 'available';
  }

  private bookable(p: Berth): boolean {
    const st = this.statusOf(p);
    return st === 'available' || st === 'selected' || st === 'in_trip';
  }

  private pricingOf(p: Berth): Pricing | null {
    return this.payload?.berthPricing?.[String(p.id)] ?? this.payload?.pricing?.[String(p.berthTypeId)] ?? null;
  }

  private statusLabel(st: Status): string {
    const labels: Record<Status, string> = {
      available: t('Available'),
      selected: t('Selected'),
      in_trip: t('In your trip'),
      held: t('On hold'),
      blocked: t('Maintenance'),
      occupied: t('Occupied'),
      nofit: t("Won't fit your vessel"),
      filtered: t('Filtered out'),
    };
    return labels[st];
  }

  // ── URL state ───────────────────────────────────────────────────────────

  private writeURL(): void {
    // Boot renders reach here too (renderBerths → setView). Staying quiet
    // until the visitor has touched the map is what stops a page load from
    // replacing #pricing with the default dates.
    if (!this.urlOwned) return;

    const parts: string[] = [`from=${this.s.arrival}`, `to=${this.s.departure}`];
    if (this.s.adults !== 2) parts.push(`adults=${this.s.adults}`);
    if (this.s.children) parts.push(`children=${this.s.children}`);
    if (this.s.vessel) parts.push(`vessel=${this.s.vessel}`);
    if (this.s.beam) parts.push(`beam=${this.s.beam}`);
    if (this.s.draft) parts.push(`draft=${this.s.draft}`);
    if (this.s.hull) parts.push(`hull=${this.s.hull}`);
    if (this.s.type !== 'all') parts.push(`type=${this.s.type}`);
    const on = Object.keys(this.s.attrs).filter((k) => this.s.attrs[k]);
    if (on.length) parts.push(`attr=${on.join(',')}`);
    if (this.s.sel) parts.push(`berth=${this.s.sel}`);
    if (this.s.view !== this.ui.view) parts.push(`view=${this.s.view}`);
    try {
      window.history.replaceState(null, '', '#' + parts.join('&'));
    } catch {
      /* sandboxed */
    }
  }

  private readURL(): void {
    const hash = (window.location.hash || '').replace(/^#/, '');
    if (!hash) return;
    for (const kv of hash.split('&')) {
      const [k, v] = kv.split('=');
      if (!v) continue;
      if (k === 'from' && /^\d{4}-\d{2}-\d{2}$/.test(v)) this.s.arrival = v;
      if (k === 'to' && /^\d{4}-\d{2}-\d{2}$/.test(v)) this.s.departure = v;
      if (k === 'adults') this.s.adults = Math.max(1, parseInt(v, 10) || 2);
      if (k === 'children') this.s.children = Math.min(6, Math.max(0, parseInt(v, 10) || 0));
      if (k === 'vessel') this.s.vessel = parseFloat(v) || 0;
      if (k === 'beam') this.s.beam = parseFloat(v) || 0;
      if (k === 'draft') this.s.draft = parseFloat(v) || 0;
      if (k === 'hull' && (v === 'sail' || v === 'motor' || v === 'multihull')) this.s.hull = v;
      if (k === 'type') this.s.type = v;
      if (k === 'attr') for (const a of v.split(',')) this.s.attrs[a] = true;
      if (k === 'berth') this.s.sel = parseInt(v, 10) || 0;
      if (k === 'view' && (v === 'map' || v === 'list')) this.s.view = v;
    }
  }

  // ── skeleton ────────────────────────────────────────────────────────────

  private el<K extends keyof HTMLElementTagNameMap>(tag: K, cls: string, parent?: Element): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (parent) parent.appendChild(node);
    return node;
  }

  private svgEl(tag: string, attrs: Record<string, string | number>, parent?: Element): SVGElement {
    const node = document.createElementNS(SVG_NS, tag);
    for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, String(v));
    if (parent) parent.appendChild(node);
    return node;
  }

  private q<T extends Element>(selector: string): T {
    const node = this.root.querySelector(selector);
    if (!node) throw new Error('missing ' + selector);
    return node as T;
  }

  private skeleton(): void {
    this.root.classList.add('cmr-map');
    this.root.classList.toggle('cmr-nomap', !this.ui.map);
    this.root.classList.toggle('cmr-novessel', !this.ui.vessel);
    this.root.innerHTML = `
      <div class="cmr-brandbar">
        <div class="cmr-name" data-cmr="title"></div>
        <button type="button" class="cmr-cart" data-cmr="cartBtn">${esc(t('Trip'))} <b data-cmr="cartCount">0</b></button>
      </div>
      <div class="cmr-banner" data-cmr="banner" hidden></div>
      <div class="cmr-search" data-cmr="search">
        <div class="cmr-field"><label>${esc(t('Arrival'))}</label><input type="date" data-cmr="arrival"></div>
        <div class="cmr-field"><label>${esc(t('Departure'))}</label><input type="date" data-cmr="departure"></div>
        <div class="cmr-field"><label>${esc(t('Adults'))}</label><select data-cmr="adults">${[1, 2, 3, 4, 5, 6, 7, 8]
          .map((n) => `<option value="${n}">${n}</option>`)
          .join('')}</select></div>
        <div class="cmr-field"><label>${esc(t('Children'))}</label><select data-cmr="children">${[0, 1, 2, 3, 4, 5, 6]
          .map((n) => `<option value="${n}">${n}</option>`)
          .join('')}</select></div>
        ${this.ui.vessel ? `<div class="cmr-field cmr-vessel"><label>${esc(this.tl('Boat length (m)'))}</label><input type="number" min="0" max="99" step="0.1" inputmode="decimal" data-cmr="vessel"></div>
        <div class="cmr-field cmr-vessel"><label>${esc(this.tl('Beam (m)'))}</label><input type="number" min="0" max="30" step="0.1" inputmode="decimal" data-cmr="beam"></div>
        <div class="cmr-field cmr-vessel"><label>${esc(this.tl('Draft (m)'))}</label><input type="number" min="0" max="15" step="0.1" inputmode="decimal" data-cmr="draft"></div>
        <div class="cmr-field cmr-vessel"><label>${esc(t('Boat type'))}</label><select data-cmr="hull"><option value="">${esc(t('Any'))}</option><option value="sail">${esc(t('Sailing boat'))}</option><option value="motor">${esc(t('Motor boat'))}</option><option value="multihull">${esc(t('Multihull'))}</option></select></div>` : ''}
      </div>
      <div class="cmr-error" data-cmr="error" hidden></div>
      <div class="cmr-filters" data-cmr="filters"></div>
      <div class="cmr-stage" data-cmr="stage">
        <div class="cmr-canvas" data-cmr="canvas">
          <div class="cmr-tip" data-cmr="tip" aria-hidden="true"></div>
          <div class="cmr-legend"><h4>${esc(t('Berth status'))}</h4><ul data-cmr="legend"></ul></div>
          <div class="cmr-zoomctl">
            <button type="button" data-cmr="zin" aria-label="${esc(t('Zoom in'))}">+</button>
            <button type="button" data-cmr="zout" aria-label="${esc(t('Zoom out'))}">&#8722;</button>
            <button type="button" data-cmr="zreset" aria-label="${esc(t('Reset view'))}">&#10226;</button>
          </div>
        </div>
        <aside class="cmr-panel cmr-empty" data-cmr="panel" aria-live="polite">
          <p>${esc(t('Select a berth on the map to see services, fit and the total for your dates.'))}</p>
        </aside>
      </div>
      <div class="cmr-listwrap" data-cmr="listwrap"><div class="cmr-rows" data-cmr="rows"></div></div>
      <div class="cmr-tripbar" data-cmr="tripbar" role="region" aria-label="${esc(t('Your trip'))}" hidden>
        <div class="cmr-tripbar-sum">
          <b class="cmr-tripbar-total" data-cmr="tripbarTotal"></b>
          <span class="cmr-tripbar-sub" data-cmr="tripbarSub"></span>
        </div>
        <button type="button" class="cmr-addbtn cmr-tripbar-go" data-cmr="tripbarGo">${esc(t('Continue to checkout'))}</button>
      </div>
      <div class="cmr-checkout" data-cmr="checkout" hidden></div>
    `;

    const arrival = this.q<HTMLInputElement>('[data-cmr="arrival"]');
    const departure = this.q<HTMLInputElement>('[data-cmr="departure"]');
    const adults = this.q<HTMLSelectElement>('[data-cmr="adults"]');
    const children = this.q<HTMLSelectElement>('[data-cmr="children"]');
    const vessel = this.root.querySelector<HTMLInputElement>('[data-cmr="vessel"]');
    arrival.value = this.s.arrival;
    departure.value = this.s.departure;
    adults.value = String(this.s.adults);
    children.value = String(this.s.children);
    if (vessel) vessel.value = this.s.vessel ? String(this.shown(this.s.vessel)) : '';
    const beam = this.root.querySelector<HTMLInputElement>('[data-cmr="beam"]');
    const draft = this.root.querySelector<HTMLInputElement>('[data-cmr="draft"]');
    if (beam) beam.value = this.s.beam ? String(this.shown(this.s.beam)) : '';
    if (draft) draft.value = this.s.draft ? String(this.shown(this.s.draft)) : '';
    const hull = this.root.querySelector<HTMLSelectElement>('[data-cmr="hull"]');
    if (hull) hull.value = this.s.hull;

    const onDates = () => {
      // In calendar mode the fields show a localised date and the popover has
      // already written the ISO state, so only a real date input is parsed.
      if (arrival.type === 'date' && departure.type === 'date') {
        if (!arrival.value || !departure.value || arrival.value >= departure.value) return;
        this.s.arrival = arrival.value;
        this.s.departure = departure.value;
      }
      this.writeURL();
      void this.refetch();
    };
    arrival.addEventListener('change', onDates);
    departure.addEventListener('change', onDates);
    adults.addEventListener('change', () => {
      this.s.adults = parseInt(adults.value, 10) || 2;
      this.writeURL();
      void this.refetch();
    });
    children.addEventListener('change', () => {
      this.s.children = parseInt(children.value, 10) || 0;
      this.writeURL();
      void this.refetch();
    });
    vessel?.addEventListener('input', () => {
      this.s.vessel = this.metres(vessel.value);
      this.boatChanged();
    });
    beam?.addEventListener('input', () => {
      this.s.beam = this.metres(beam.value);
      this.boatChanged();
    });
    draft?.addEventListener('input', () => {
      this.s.draft = this.metres(draft.value);
      this.boatChanged();
    });
    hull?.addEventListener('change', () => {
      this.s.hull = hull.value as ViewState['hull'];
      this.boatChanged();
    });

    this.installCalendar(arrival, departure, onDates);

    this.q<HTMLButtonElement>('[data-cmr="zin"]').addEventListener('click', () => this.zoomBy(1.25));
    this.q<HTMLButtonElement>('[data-cmr="zout"]').addEventListener('click', () => this.zoomBy(1 / 1.25));
    this.q<HTMLButtonElement>('[data-cmr="zreset"]').addEventListener('click', () => {
      this.s.zoom = 1;
      this.s.tx = 0;
      this.s.ty = 0;
      this.applyTransform();
    });

    // drag to pan — canvas-level, berths handle their own pointerdown
    const canvas = this.q<HTMLElement>('[data-cmr="canvas"]');
    let dragging = false;
    let lx = 0;
    let ly = 0;
    canvas.addEventListener('pointerdown', (e) => {
      if ((e.target as Element).closest('g.cmr-berth')) return;
      dragging = true;
      lx = e.clientX;
      ly = e.clientY;
    });
    window.addEventListener('pointermove', (e) => {
      if (!dragging || !this.svg || !this.payload) return;
      const rect = this.svg.getBoundingClientRect();
      if (!rect.width) return;
      const k = this.payload.config.width / rect.width;
      this.s.tx += (e.clientX - lx) * k;
      this.s.ty += (e.clientY - ly) * k;
      lx = e.clientX;
      ly = e.clientY;
      this.applyTransform();
    });
    window.addEventListener('pointerup', () => {
      dragging = false;
    });

    this.q<HTMLButtonElement>('[data-cmr="cartBtn"]').addEventListener('click', () => {
      if (this.cart.length > 0) this.setView('checkout');
    });

    this.q<HTMLButtonElement>('[data-cmr="tripbarGo"]').addEventListener('click', () => this.setView('checkout'));
    this.renderTripBar();

    // A themed page can resize the map's container without the window
    // changing at all, so observe the stage rather than listening to
    // window resize.
    const stage = this.q<HTMLElement>('[data-cmr="stage"]');
    if (typeof ResizeObserver !== 'undefined') {
      new ResizeObserver(() => this.syncStageHeight()).observe(stage);
    } else {
      window.addEventListener('resize', () => this.syncStageHeight());
    }

    this.buildLegend();
  }

  private banner(kind: 'ok' | 'warn' | '', html: string): void {
    const box = this.q<HTMLElement>('[data-cmr="banner"]');
    box.hidden = html === '';
    box.className = 'cmr-banner' + (kind === 'ok' ? ' cmr-ok' : kind === 'warn' ? ' cmr-warn' : '');
    box.innerHTML = html;
  }

  private showError(message: string): void {
    const box = this.q<HTMLElement>('[data-cmr="error"]');
    box.hidden = message === '';
    box.textContent = message;
  }

  // ── filters bar ─────────────────────────────────────────────────────────

  // ── date picker ─────────────────────────────────────────────────────────

  /**
   * Takes the date fields over with the availability calendar — desktop only.
   *
   * Below the map breakpoint the native inputs are left completely alone: a
   * platform date sheet is the better control on touch, and it costs no
   * bundle. On desktop the inputs become readonly text showing a localised
   * date, because a native picker cannot be themed, cannot carry the brand
   * accent, and knows nothing about what the marina has left.
   *
   * The ISO values stay the state of record; the popover writes them back
   * through the same onDates path the native inputs used, so the refresh
   * remains exactly ONE /marina-map request per change.
   */
  private installCalendar(arrival: HTMLInputElement, departure: HTMLInputElement, onDates: () => void): void {
    const query = window.matchMedia('(min-width: 900px)');
    const display = (day: string): string => {
      try {
        return new Intl.DateTimeFormat(this.dateLocale(), { day: 'numeric', month: 'short', year: 'numeric' }).format(
          new Date(`${day}T12:00:00`),
        );
      } catch {
        return day;
      }
    };

    const asText = (input: HTMLInputElement, day: string): void => {
      input.type = 'text';
      input.readOnly = true;
      input.value = display(day);
      input.setAttribute('aria-haspopup', 'dialog');
      input.autocomplete = 'off';
    };
    const asDate = (input: HTMLInputElement, day: string): void => {
      input.type = 'date';
      input.readOnly = false;
      input.value = day;
      input.removeAttribute('aria-haspopup');
    };

    const calendar = new RangeCalendar(
      {
        root: this.root,
        anchor: this.q<HTMLElement>('[data-cmr="search"]'),
        locale: this.dateLocale(),
        weekStart: typeof this.boot.weekStart === 'number' ? this.boot.weekStart : 1,
        months: 2,
        t,
        load: async (from, months) => {
          try {
            return await this.api<CalendarPayload>(
              'GET',
              `marina-map/calendar?${new URLSearchParams({
                property_id: String(this.boot.propertyId),
                from,
                months: String(months),
                session_key: this.session,
              }).toString()}`,
            );
          } catch {
            // Hints are a convenience; never block date selection on them.
            return null;
          }
        },
        activeType: () => this.s.type,
        onPick: (from, to) => {
          arrival.value = query.matches ? display(from) : from;
          departure.value = query.matches ? display(to) : to;
          this.s.arrival = from;
          this.s.departure = to;
          onDates();
        },
      },
      this.s.arrival,
      this.s.departure,
    );
    this.calendar = calendar;

    const openFor = (which: 'arrival' | 'departure', input: HTMLInputElement) => (event: Event) => {
      if (!query.matches) return;
      event.preventDefault();
      calendar.setRange(this.s.arrival, this.s.departure);
      calendar.open(which, input);
    };

    for (const [which, input] of [
      ['arrival', arrival],
      ['departure', departure],
    ] as const) {
      input.addEventListener('click', openFor(which, input));
      input.addEventListener('keydown', (event) => {
        if (!query.matches) return;
        if (event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown') {
          openFor(which, input)(event);
        }
      });
    }

    const applyMode = (): void => {
      if (query.matches) {
        asText(arrival, this.s.arrival);
        asText(departure, this.s.departure);
      } else {
        calendar.close(false);
        asDate(arrival, this.s.arrival);
        asDate(departure, this.s.departure);
      }
    };
    applyMode();
    // A resize across the breakpoint must not strand the guest with a dead
    // field, so the fields switch modes with it.
    query.addEventListener('change', applyMode);
  }

  private dateLocale(): string {
    return this.boot.dateLocale && this.boot.dateLocale !== '' ? this.boot.dateLocale : 'en';
  }

  // ── per-berth availability strip ────────────────────────────────────────

  /**
   * Fills the detail panel strip for one berth.
   *
   * THIS one may promise. The marina-level calendar deals in counts, which
   * cannot prove a range is bookable; a single berth's own nights are
   * definitive, so free here means this exact berth is yours to take.
   *
   * One request per berth, cached for the life of the page and dropped when a
   * hold changes what is left. Fails soft: no strip is better than an error in
   * a panel whose job is to sell the berth.
   */
  private async fillStrip(berth: Berth, host: HTMLElement): Promise<void> {
    const nights = await this.berthNights(berth.id);
    // The guest may have clicked on to another berth while this was in flight.
    if (!nights || this.s.sel !== berth.id || !host.isConnected) return;

    const typeKey = String(berth.berthTypeId);
    const stay = Math.max(1, this.nights());
    const span = Math.max(14, Math.min(21, stay + 7));
    const start = this.s.arrival;
    const free = (day: string): boolean | null => {
      const night = nights[day];
      if (!night) return null;
      if (night.closed?.[typeKey]) return false;
      return (night.free[typeKey] ?? 0) > 0;
    };

    const weekday = new Intl.DateTimeFormat(this.dateLocale(), { weekday: 'narrow' });
    const longDate = new Intl.DateTimeFormat(this.dateLocale(), { weekday: 'long', day: 'numeric', month: 'long' });

    const cells: string[] = [];
    let known = 0;
    for (let i = 0; i < span; i++) {
      const day = addDays(start, i);
      const state = free(day);
      if (state !== null) known++;
      const inStay = i < stay;
      const classes = ['cmr-strip-day'];
      if (state === false) classes.push('cmr-taken');
      if (state === null) classes.push('cmr-unknown');
      if (inStay) classes.push('cmr-instay');
      const label = `${longDate.format(toDate(day))} — ${state === false ? t('Booked') : t('Available')}`;
      cells.push(
        `<li class="${classes.join(' ')}"${state === null ? '' : ` title="${esc(label)}" aria-label="${esc(label)}"`}>
          <b>${toDate(day).getDate()}</b><span aria-hidden="true">${esc(weekday.format(toDate(day)))}</span>
        </li>`,
      );
    }
    if (known === 0) return;

    // When the chosen dates are taken, point at the first window that fits
    // rather than leaving the guest to hunt for one.
    let note = '';
    const stayFree = (from: string): boolean => {
      for (let i = 0; i < stay; i++) {
        if (free(addDays(from, i)) !== true) return false;
      }
      return true;
    };
    if (!stayFree(start)) {
      let found = '';
      for (let i = 1; i <= 60 && found === ''; i++) {
        const candidate = addDays(start, i);
        if (nights[candidate] && stayFree(candidate)) found = candidate;
      }
      if (found !== '') {
        const pretty = new Intl.DateTimeFormat(this.dateLocale(), { day: 'numeric', month: 'short' }).format(toDate(found));
        note = `<p class="cmr-strip-note">${esc(
          t('Next free window for %1$s nights starts %2$s.').replace('%1$s', String(stay)).replace('%2$s', pretty),
        )}</p>`;
      }
    }

    host.innerHTML = `
      <h4>${esc(t('Night-by-night availability'))}</h4>
      <ul class="cmr-strip-days">${cells.join('')}</ul>
      ${note}`;
  }

  /** Cached per-berth nights; the cache is dropped whenever a hold changes. */
  private async berthNights(berthId: number): Promise<Record<string, CalendarNight> | null> {
    const cached = this.stripCache.get(berthId);
    if (cached) return cached;
    try {
      const payload = await this.api<CalendarPayload>(
        'GET',
        `marina-map/calendar?${new URLSearchParams({
          property_id: String(this.boot.propertyId),
          from: firstOfMonth(this.s.arrival),
          months: '2',
          berth_id: String(berthId),
          session_key: this.session,
        }).toString()}`,
      );
      this.stripCache.set(berthId, payload.nights);
      return payload.nights;
    } catch {
      return null;
    }
  }

  private buildFilters(): void {
    if (!this.payload) return;
    const host = this.q<HTMLElement>('[data-cmr="filters"]');
    host.innerHTML = '';
    // Nothing to filter and nothing to toggle: no bar at all.
    host.hidden = !this.ui.filters && !this.ui.map;

    const typeChip = (slug: string, label: string, color?: string) => {
      const b = this.el('button', 'cmr-chip', host);
      b.type = 'button';
      b.textContent = label;
      // The prototype's wayfinding dot: which KIND of berth, never its
      // state. 'All' deliberately has none. Server-supplied, but validated
      // before it reaches a style attribute.
      if (color !== undefined && /^#[0-9a-f]{6}$/i.test(color)) {
        const dot = document.createElement('i');
        dot.className = 'cmr-dot';
        dot.style.background = color;
        b.insertBefore(dot, b.firstChild);
      }
      b.setAttribute('aria-pressed', String(this.s.type === slug));
      b.addEventListener('click', () => {
        this.s.type = slug;
        host.querySelectorAll('.cmr-chip[data-type]').forEach((o) => {
          o.setAttribute('aria-pressed', String((o as HTMLElement).dataset.type === slug));
        });
        this.afterFilterChange();
      });
      b.dataset.type = slug;
    };
    if (this.ui.filters) {
      typeChip('all', t('All'));
      for (const type of this.payload.berthTypes) typeChip(type.slug, type.name, type.color);
      this.el('span', 'cmr-sep', host);
    }

    const attrChip = (key: string, label: string) => {
      const b = this.el('button', 'cmr-chip', host);
      b.type = 'button';
      b.textContent = label;
      b.setAttribute('aria-pressed', String(!!this.s.attrs[key]));
      b.addEventListener('click', () => {
        this.s.attrs[key] = !this.s.attrs[key];
        b.setAttribute('aria-pressed', String(!!this.s.attrs[key]));
        this.afterFilterChange();
      });
    };
    if (this.ui.filters) {
      attrChip('accessible', t('Accessible'));
      attrChip('amp32', '32A');
      attrChip('water', t('Water'));
      attrChip('sewer', t('Pump-out'));
    }

    this.el('span', 'cmr-spacer', host);
    const count = this.el('span', 'cmr-count', host);
    count.dataset.cmr = 'count';
    count.textContent = '—';

    if (!this.ui.map) return; // list-only: there is nothing to toggle to
    const tog = this.el('div', 'cmr-viewtog', host);
    tog.setAttribute('role', 'group');
    tog.setAttribute('aria-label', t('View'));
    (['map', 'list'] as const).forEach((view) => {
      const b = this.el('button', '', tog);
      b.type = 'button';
      b.textContent = view === 'map' ? t('Map') : t('List');
      b.dataset.view = view;
      b.setAttribute('aria-pressed', String(this.s.view === view));
      b.addEventListener('click', () => this.setView(view));
    });
  }

  private afterFilterChange(): void {
    if (this.s.sel) {
      const selected = this.payload?.berths.find((p) => p.id === this.s.sel);
      if (selected && !this.passesFilters(selected)) this.s.sel = 0;
    }
    this.paint();
    this.renderPanel();
    this.writeURL();
  }

  // ── canvas ──────────────────────────────────────────────────────────────

  private buildCanvas(): void {
    if (!this.payload) return;
    const canvas = this.q<HTMLElement>('[data-cmr="canvas"]');
    const config = this.payload.config;

    this.svg?.remove();
    const svg = this.svgEl('svg', {
      viewBox: `0 0 ${config.width} ${config.height}`,
      preserveAspectRatio: 'xMidYMid meet',
      role: 'application',
      'aria-label': t('Marina map. Use Tab to move between berths and Enter to select.'),
    }) as SVGSVGElement;
    canvas.insertBefore(svg, canvas.firstChild);
    this.svg = svg;

    const defs = this.svgEl('defs', {}, svg);
    (['held', 'blocked'] as const).forEach((kind) => {
      const pattern = this.svgEl('pattern', {
        id: `cmr-hatch-${kind}-${this.boot.propertyId}`,
        width: 7,
        height: 7,
        patternUnits: 'userSpaceOnUse',
        patternTransform: 'rotate(45)',
      }, defs);
      this.svgEl('rect', { width: 7, height: 7, fill: kind === 'held' ? 'var(--cmr-ochre)' : 'var(--cmr-brick)', 'fill-opacity': 0.55 }, pattern);
      this.svgEl('rect', { width: 3, height: 7, fill: 'var(--cmr-surface)', 'fill-opacity': 0.85 }, pattern);
    });

    const vp = this.svgEl('g', {}, svg) as SVGGElement;
    this.vp = vp;
    this.svgEl('rect', { x: 0, y: 0, width: config.width, height: config.height, fill: 'var(--cmr-ground)' }, vp);
    if (config.background) {
      this.svgEl('image', { href: config.background, x: 0, y: 0, width: config.width, height: config.height, preserveAspectRatio: 'xMidYMid slice' }, vp);
    }

    this.nodes.clear();
    const layer = this.svgEl('g', {}, vp);
    for (const berth of this.payload.berths) {
      const shape = berth.shape;
      if (!shape) continue;
      const g = this.svgEl('g', {
        tabindex: 0,
        role: 'button',
        class: 'cmr-berth',
        transform: `rotate(${shape.rot} ${shape.x} ${shape.y})`,
      }, layer) as SVGGElement;
      const rect = this.svgEl('rect', {
        x: shape.x - shape.w / 2,
        y: shape.y - shape.h / 2,
        width: shape.w,
        height: shape.h,
        rx: 3,
        'stroke-width': 1.5,
        'vector-effect': 'non-scaling-stroke',
      }, g) as SVGRectElement;
      const label = this.svgEl('text', {
        x: shape.x,
        y: shape.y + 3.5,
        'text-anchor': 'middle',
        'font-size': 11,
        'font-family': 'ui-monospace, monospace',
        'font-weight': 500,
        'pointer-events': 'none',
      }, g) as SVGTextElement;
      label.textContent = berth.code;
      this.nodes.set(berth.id, { g, rect, label });

      g.addEventListener('click', () => this.select(berth.id));
      g.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          this.select(berth.id);
        }
      });
      g.addEventListener('pointerenter', (e) => this.showTip(berth, e));
      g.addEventListener('pointermove', (e) => this.moveTip(e));
      g.addEventListener('pointerleave', () => this.hideTip());
      g.addEventListener('focus', () => this.showTipAtNode(berth));
      g.addEventListener('blur', () => this.hideTip());
    }
    this.applyTransform();
    this.setView(this.s.view);
    this.syncStageHeight();
    if (this.s.sel) this.renderPanel();
  }

  /**
   * Sizes the stage from the MAP's aspect — which the map can afford,
   * because on wide screens the detail panel floats OVER the canvas
   * (see .cmr-panel) instead of sitting beside it in the row.
   *
   * That is what dissolves the old three-way bind. As flex siblings the
   * two split the row's width: the panel's 336px starved the canvas,
   * whose aspect height then could not seat the panel's content —
   * capping the panel put a scrollbar inside it, growing the row
   * letterboxed the fixed-aspect plan. Overlaid, the canvas keeps the
   * full row width and its aspect height rises past what the complete
   * panel needs, so the photo, the night-by-night strip and the rate
   * card all fit on the map with nothing folded, shrunk or scrolled.
   * Below the breakpoint the stage stacks and the stylesheet takes over.
   */
  private syncStageHeight(): void {
    const stage = this.root.querySelector<HTMLElement>('[data-cmr="stage"]');
    const canvas = this.root.querySelector<HTMLElement>('[data-cmr="canvas"]');
    const config = this.payload?.config;
    if (!stage || !canvas) return;

    if (!config || config.width <= 0 || !window.matchMedia('(min-width: 1160px)').matches) {
      canvas.style.height = '';
      stage.style.minHeight = '';
      return;
    }

    const width = canvas.clientWidth;
    if (width <= 0) return;
    /*
     * The natural aspect governs; the floor only catches a genuinely
     * extreme plan (a 4000x400 canvas would otherwise render 70px tall),
     * and is deliberately low enough that an ordinary map never hits it
     * and gets padding back.
     */
    const height = Math.round(Math.min(900, Math.max(320, width * (config.height / config.width))));
    const next = `${height}px`;
    if (canvas.style.height === next) return;
    canvas.style.height = next;
    stage.style.minHeight = '0px';
  }

  private fillFor(st: Status): string {
    const fills: Record<Status, string> = {
      available: 'var(--cmr-ochre)',
      selected: 'var(--cmr-pine)',
      in_trip: 'var(--cmr-pine)',
      held: `url(#cmr-hatch-held-${this.boot.propertyId})`,
      blocked: `url(#cmr-hatch-blocked-${this.boot.propertyId})`,
      occupied: 'var(--cmr-slate)',
      nofit: 'var(--cmr-surface-2)',
      filtered: 'var(--cmr-surface-3)',
    };
    return fills[st];
  }

  private paint(): void {
    if (!this.payload) return;
    let bookableCount = 0;
    let placedCount = 0;
    for (const berth of this.payload.berths) {
      const node = this.nodes.get(berth.id);
      if (!node) continue;
      placedCount++;
      const st = this.statusOf(berth);
      node.rect.setAttribute('fill', this.fillFor(st));
      node.rect.setAttribute('fill-opacity', st === 'filtered' ? '0.45' : '1');
      node.rect.setAttribute('stroke', st === 'nofit' ? 'var(--cmr-muted)' : st === 'selected' || st === 'in_trip' ? 'var(--cmr-ink)' : 'var(--cmr-line)');
      node.rect.setAttribute('stroke-dasharray', st === 'nofit' ? '4 3' : 'none');
      node.rect.setAttribute('stroke-width', st === 'selected' || st === 'in_trip' ? '2.5' : '1.5');
      node.g.setAttribute('opacity', st === 'filtered' ? '0.5' : '1');
      node.g.style.cursor = this.bookable(berth) ? 'pointer' : 'default';
      node.label.setAttribute('fill', st === 'available' || st === 'selected' || st === 'in_trip' ? '#fff' : 'var(--cmr-muted)');
      const pricing = this.pricingOf(berth);
      const priceNote = this.bookable(berth) && pricing?.perNight !== undefined ? `, ${money(pricing.perNight, pricing.currency ?? 'USD')} ${t('per night')}` : '';
      node.g.setAttribute('aria-label', `${berth.code}, ${berth.typeName}, ${this.statusLabel(st)}${priceNote}`);
      if (this.bookable(berth)) bookableCount++;
    }
    const count = this.root.querySelector('[data-cmr="count"]');
    if (count) count.textContent = t('%1$s of %2$s bookable').replace('%1$s', String(bookableCount)).replace('%2$s', String(placedCount));
    this.renderList();
  }

  private buildLegend(): void {
    const ul = this.q<HTMLElement>('[data-cmr="legend"]');
    ul.innerHTML = '';
    const entries: Array<[Status, string, (i: HTMLElement) => void]> = [
      ['available', t('Available'), (i) => (i.style.background = 'var(--cmr-ochre)')],
      ['selected', t('Selected'), (i) => (i.style.background = 'var(--cmr-pine)')],
      ['held', t('On hold'), (i) => {
        i.style.background = 'var(--cmr-ochre)';
        i.style.backgroundImage = 'repeating-linear-gradient(45deg,transparent 0 3px,var(--cmr-surface) 3px 5px)';
      }],
      ['occupied', t('Occupied'), (i) => (i.style.background = 'var(--cmr-slate)')],
      ['blocked', t('Maintenance'), (i) => {
        i.style.background = 'var(--cmr-brick)';
        i.style.backgroundImage = 'repeating-linear-gradient(45deg,transparent 0 3px,var(--cmr-surface) 3px 5px)';
      }],
      ['nofit', t("Won't fit"), (i) => {
        i.style.background = 'var(--cmr-surface-2)';
        i.style.border = '1.5px dashed var(--cmr-muted)';
      }],
      ['filtered', t('Filtered out'), (i) => {
        i.style.background = 'var(--cmr-surface-3)';
        i.style.opacity = '0.55';
      }],
    ];
    for (const [, label, decorate] of entries) {
      const li = document.createElement('li');
      const i = document.createElement('i');
      decorate(i);
      li.appendChild(i);
      li.appendChild(document.createTextNode(label));
      ul.appendChild(li);
    }
  }

  // ── transform ───────────────────────────────────────────────────────────

  private applyTransform(): void {
    this.vp?.setAttribute('transform', `translate(${this.s.tx.toFixed(1)},${this.s.ty.toFixed(1)}) scale(${this.s.zoom.toFixed(3)})`);
    const zin = this.root.querySelector('[data-cmr="zin"]') as HTMLButtonElement | null;
    const zout = this.root.querySelector('[data-cmr="zout"]') as HTMLButtonElement | null;
    if (zin) zin.disabled = this.s.zoom >= MAXZ - 0.001;
    if (zout) zout.disabled = this.s.zoom <= MINZ + 0.001;
  }

  private zoomBy(factor: number): void {
    if (!this.payload) return;
    const z = Math.min(MAXZ, Math.max(MINZ, this.s.zoom * factor));
    const cx = this.payload.config.width / 2;
    const cy = this.payload.config.height / 2;
    this.s.tx = cx - (cx - this.s.tx) * (z / this.s.zoom);
    this.s.ty = cy - (cy - this.s.ty) * (z / this.s.zoom);
    this.s.zoom = z;
    this.applyTransform();
  }

  /** Minimum pan only; zoom untouched (prototype decision note #01). */
  private panIntoView(berth: Berth): void {
    if (!berth.shape || !this.payload) return;
    const inset = 90;
    const width = this.payload.config.width;
    const height = this.payload.config.height;
    /*
     * On wide screens the floating detail card covers the right edge of
     * the canvas. Count its screen footprint (336px card + 2x12px gaps),
     * converted into plan units, as part of the frame — the berth the
     * guest just chose must never vanish under its own details.
     */
    let rightInset = inset;
    if (window.matchMedia('(min-width: 1160px)').matches) {
      const canvasWidth = this.root.querySelector<HTMLElement>('[data-cmr="canvas"]')?.clientWidth ?? 0;
      if (canvasWidth > 0) rightInset = inset + 372 * (width / canvasWidth);
    }
    const sx = berth.shape.x * this.s.zoom + this.s.tx;
    const sy = berth.shape.y * this.s.zoom + this.s.ty;
    if (sx < inset) this.s.tx += inset - sx;
    if (sx > width - rightInset) this.s.tx += width - rightInset - sx;
    if (sy < inset) this.s.ty += inset - sy;
    if (sy > height - inset) this.s.ty += height - inset - sy;
    this.applyTransform();
  }

  // ── tooltip ─────────────────────────────────────────────────────────────

  private tipText(berth: Berth): string {
    const st = this.statusOf(berth);
    if (st === 'nofit') return `${esc(berth.code)} · ${esc(t("won't fit your boat"))}<span class="cmr-m">${esc(this.limitsText(berth))}</span>`;
    if (st === 'held') return `${esc(berth.code)} · ${esc(t('on hold'))}`;
    if (st === 'blocked') return `${esc(berth.code)} · ${esc(t('maintenance'))}`;
    if (st === 'occupied') return `${esc(berth.code)} · ${esc(t('occupied'))}`;
    if (st === 'filtered') return `${esc(berth.code)} · ${esc(t('filtered out'))}`;
    if (st === 'in_trip') return `${esc(berth.code)} · ${esc(t('in your trip'))}`;
    const pricing = this.pricingOf(berth);
    const price = pricing?.perNight !== undefined ? `<span class="cmr-m">${esc(money(pricing.perNight, pricing.currency ?? 'USD'))}${esc(t('/night'))}</span>` : '';
    return `${esc(berth.code)} · ${esc(berth.typeName)}${price}`;
  }

  private showTip(berth: Berth, e: PointerEvent): void {
    const tip = this.q<HTMLElement>('[data-cmr="tip"]');
    tip.innerHTML = this.tipText(berth);
    tip.classList.add('cmr-on');
    this.moveTip(e);
  }

  private moveTip(e: PointerEvent): void {
    const tip = this.q<HTMLElement>('[data-cmr="tip"]');
    const rect = this.q<HTMLElement>('[data-cmr="canvas"]').getBoundingClientRect();
    tip.style.left = `${e.clientX - rect.left}px`;
    tip.style.top = `${e.clientY - rect.top}px`;
  }

  private showTipAtNode(berth: Berth): void {
    if (!berth.shape || !this.svg || !this.payload) return;
    const tip = this.q<HTMLElement>('[data-cmr="tip"]');
    const rect = this.svg.getBoundingClientRect();
    const k = rect.width / this.payload.config.width;
    tip.innerHTML = this.tipText(berth);
    tip.classList.add('cmr-on');
    tip.style.left = `${(berth.shape.x * this.s.zoom + this.s.tx) * k}px`;
    tip.style.top = `${(berth.shape.y * this.s.zoom + this.s.ty) * k}px`;
  }

  private hideTip(): void {
    this.root.querySelector('[data-cmr="tip"]')?.classList.remove('cmr-on');
  }

  // ── selection + panel ───────────────────────────────────────────────────

  /** The berth's type is booked by type: the marina assigns the berth. */
  private byType(berth: Berth): boolean {
    return this.payload?.berthTypes.find((type) => type.id === berth.berthTypeId)?.bookingMode === 'type';
  }

  private select(id: number, anyOfType = false): void {
    const berth = this.payload?.berths.find((p) => p.id === id);
    if (!berth) return;
    this.anyOfType = anyOfType && this.byType(berth);
    if (this.s.sel !== id) this.photoIdx = 0;
    this.s.sel = id;
    this.hideTip();
    this.paint();
    this.panIntoView(berth);
    this.renderPanel();
    this.writeURL();
  }

  private renderPanel(): void {
    const panel = this.q<HTMLElement>('[data-cmr="panel"]');
    const berth = this.payload?.berths.find((p) => p.id === this.s.sel) ?? null;
    if (!berth) {
      panel.className = 'cmr-panel cmr-empty';
      panel.innerHTML = `<p>${esc(t('Select a berth on the map to see services, fit and the total for your dates.'))}</p>`;
      this.root.querySelector('[data-cmr="stage"]')?.classList.remove('cmr-open');
      return;
    }
    const st = this.statusOf(berth);
    const canBook = this.bookable(berth);
    const inTrip = this.cart.includes(berth.id);
    const pricing = this.pricingOf(berth);
    const nights = this.nights();
    const currency = pricing?.currency ?? this.payload?.property.currency ?? 'USD';

    const limits = this.limitsText(berth);
    const misfit = this.misfitOf(berth);
    const power = berth.amps ? `<b>${berth.amps}A</b> · ` : '';
    const boatGiven = this.s.vessel > 0 || this.s.beam > 0 || this.s.draft > 0;
    const fitLine = limits === ''
      ? `<div class="cmr-fit">${power}${esc(t('No size limit on this %s.').replace('%s', this.berthWord()))}</div>`
      : misfit === null
        ? `<div class="cmr-fit">${power}${esc(t('Takes boats up to %s').replace('%s', limits))}${boatGiven ? ` ${esc(t('— yours fits.'))}` : '.'}</div>`
        : `<div class="cmr-fit cmr-no">${esc(t(misfit === 'length' ? 'Too short for your boat.' : misfit === 'beam' ? 'Too narrow for your boat.' : 'Too shallow for your boat.'))} ${esc(t('Takes boats up to %s').replace('%s', limits))}.</div>`;

    const typeNote = !this.byType(berth)
      ? ''
      : `<div class="cmr-fit">${
          this.anyOfType || inTrip
            ? esc(t('You book a %s — the marina assigns your exact berth before you arrive.').replace('%s', berth.typeName))
            : esc(t('You book a %1$s. We’ll try to give you %2$s; the marina may assign another %1$s.').split('%1$s').join(berth.typeName).replace('%2$s', berth.code))
        }</div>`;
    const statusNote = canBook ? '' : `<div class="cmr-fit cmr-no">${t('This %1$s is <b>%2$s</b> for these dates.').replace('%1$s', esc(this.berthWord())).replace('%2$s', esc(this.statusLabel(st).toLowerCase()))}</div>`;

    const attrs: string[] = [];
    if (berth.orientation) attrs.push(berth.orientation);
    if (berth.isAccessible) attrs.push(t('Step-free access'));
    for (const service of berth.hookups) attrs.push(this.serviceLabel(service));

    let rateCard = '';
    if (pricing?.unavailable) {
      rateCard = `<div class="cmr-fit cmr-no" style="margin:14px 15px 0">${esc(pricing.message ?? t('No rates configured for these dates.'))}</div>`;
    } else if (pricing?.total !== undefined) {
      const breakdownRows: string[] = [];
      breakdownRows.push(`<tr><td>${esc(t('%s nights lodging').replace('%s', String(nights)))}</td><td>${esc(money((pricing.total ?? 0) - (pricing.tax?.mode === 'exclusive' ? pricing.tax.amount : 0), currency))}</td></tr>`);
      if (pricing.length && pricing.length.basis === 'per_length') {
        breakdownRows.push(`<tr><td>${esc(t('Charged length'))}</td><td>${esc(String(pricing.length.units))} ${esc(pricing.length.unit)}</td></tr>`);
      }
      if (pricing.length && pricing.length.surcharge > 0) {
        breakdownRows.push(`<tr><td>${esc(t('Multihull surcharge (%s%)').replace('%s', String(pricing.length.multihullPct)))}</td><td>${esc(money(pricing.length.surcharge, currency))}</td></tr>`);
      }
      if (pricing.tax) breakdownRows.push(`<tr><td>${esc(t('Tax (%s%)').replace('%s', String(pricing.tax.rate)))}</td><td>${esc(money(pricing.tax.amount, currency))}</td></tr>`);
      if (pricing.touristTax) {
        breakdownRows.push(
          `<tr><td>${esc(pricing.touristTax.label)}${pricing.touristTax.includedInTotal ? '' : ' ' + esc(t('(collected on arrival)'))}</td><td>${esc(money(pricing.touristTax.amount, currency))}</td></tr>`,
        );
      }
      rateCard = `
        <div class="cmr-rate">
          <div class="cmr-lbl">${esc((nights === 1 ? t('Total for %s night') : t('Total for %s nights')).replace('%s', String(nights)))}</div>
          <div class="cmr-total">${esc(money(pricing.total, currency))} <i>${esc(t('incl. tax'))}</i></div>
          <div class="cmr-sub">${esc(money(pricing.perNight ?? 0, currency))} ${esc(t('average per night'))}${
            pricing.touristTax && !pricing.touristTax.includedInTotal
              ? ` · + ${esc(money(pricing.touristTax.amount, currency))} ${esc(pricing.touristTax.label.toLowerCase())} ${esc(t('on arrival'))}`
              : ''
          }</div>
          <details><summary>${esc(t('Rate breakdown'))}</summary><table><tbody>${breakdownRows.join('')}</tbody></table></details>
        </div>`;
    }

    // The prototype's panel leads with a photo block (fake "1 / 4" gallery);
    // here it renders only when the berth's TYPE actually has photos, so a
    // marina without imagery keeps today's photo-less panel.
    const photos = this.typePhotos(berth);
    if (this.photoIdx >= photos.length) this.photoIdx = 0;
    /*
     * The header rides ON the photo rather than under it. Stacked, the two
     * together cost more height than the panel has beside a fixed-aspect
     * map — and a title over its own picture is the stronger card anyway.
     * Without a photo it falls back to a plain block.
     */
    const headBlock = `
        <div class="cmr-phead${photos.length > 0 ? ' cmr-over' : ''}">
          <span class="cmr-badge">${esc(berth.typeName)}</span>
          <h3>${esc(berth.typeName)}</h3>
          <div class="cmr-pmeta"><span>${esc(t('Up to %s on board').replace('%s', String(berth.sleeps)))}</span><span>·</span>${this.anyOfType ? '' : `<span class="cmr-code">${esc(this.berthWord(true))} ${esc(berth.code)}</span>`}</div>
        </div>`;

    const photoBlock = photos.length === 0
      ? ''
      : `
        <div class="cmr-photo">
          <img data-cmr="pimg" src="${esc(photos[this.photoIdx].url)}" alt="${esc(photos[this.photoIdx].alt || berth.typeName)}" loading="lazy" />
          ${photos.length > 1
            ? `<button class="cmr-pnav cmr-prev" type="button" data-cmr="pprev" aria-label="${esc(t('Previous photo'))}">&#8249;</button>
               <button class="cmr-pnav cmr-next" type="button" data-cmr="pnext" aria-label="${esc(t('Next photo'))}">&#8250;</button>
               <span class="cmr-cnt cmr-mono" data-cmr="pcnt" aria-hidden="true">${this.photoIdx + 1} / ${photos.length}</span>`
            : ''}
          ${headBlock}
        </div>`;

    panel.className = 'cmr-panel';
    this.root.querySelector('[data-cmr="stage"]')?.classList.add('cmr-open');
    panel.innerHTML = `
      <button class="cmr-x" type="button" data-cmr="pclose" aria-label="${esc(t('Close details'))}">&#215;</button>
      <div class="cmr-pbody">
        ${photoBlock}
        ${photos.length === 0 ? headBlock : ''}
        <div class="cmr-pinner">
          ${fitLine}
          ${typeNote}
          ${statusNote}
          <div class="cmr-attrs">${attrs.map((a) => `<span>${esc(a)}</span>`).join('')}</div>
          <div class="cmr-strip" data-cmr="strip"></div>
        </div>
        ${rateCard}
      </div>
      <div class="cmr-pfoot">
        ${inTrip
          ? `<button class="cmr-addbtn" type="button" data-cmr="pcheckout">${esc(
              t('Continue to checkout — %s').replace('%s', money(this.tripSummary().total, this.tripSummary().currency)),
            )}</button>
             <button class="cmr-linkbtn" type="button" data-cmr="padd">${esc(t('Remove %s from trip').replace('%s', berth.code))}</button>`
          : `<button class="cmr-addbtn" type="button" data-cmr="padd"${canBook && pricing?.total !== undefined ? '' : ' disabled'}>${
              canBook
                ? this.byType(berth)
                  ? esc(t('Add a %s to trip').replace('%s', berth.typeName))
                  : t('Add %s to trip').replace('%s', esc(berth.code))
                : esc(t('Not available for these dates'))
            }</button>`}
      </div>`;

    this.q<HTMLButtonElement>('[data-cmr="pclose"]').addEventListener('click', () => {
      this.s.sel = 0;
      this.paint();
      this.renderPanel();
      // List-only: the details ARE the "map" view; closing goes back.
      if (!this.ui.map) this.setView('list');
      this.writeURL();
    });
    const addBtn = this.q<HTMLButtonElement>('[data-cmr="padd"]');
    addBtn.addEventListener('click', () => void this.toggleTrip(berth, addBtn));
    panel.querySelector('[data-cmr="pcheckout"]')?.addEventListener('click', () => this.setView('checkout'));

    this.syncStageHeight();

    const strip = panel.querySelector<HTMLElement>('[data-cmr="strip"]');
    if (strip) void this.fillStrip(berth, strip);

    if (photos.length > 1) {
      // Cycle in place instead of re-rendering the panel, so focus and the
      // panel's scroll position survive browsing the gallery.
      const img = panel.querySelector<HTMLImageElement>('[data-cmr="pimg"]');
      const cnt = panel.querySelector<HTMLElement>('[data-cmr="pcnt"]');
      const show = (step: number) => {
        this.photoIdx = (this.photoIdx + step + photos.length) % photos.length;
        if (img) {
          img.src = photos[this.photoIdx].url;
          img.alt = photos[this.photoIdx].alt || berth.typeName;
        }
        if (cnt) cnt.textContent = `${this.photoIdx + 1} / ${photos.length}`;
      };
      panel.querySelector('[data-cmr="pprev"]')?.addEventListener('click', () => show(-1));
      panel.querySelector('[data-cmr="pnext"]')?.addEventListener('click', () => show(1));
    }
  }

  private typePhotos(berth: Berth): TypePhoto[] {
    return this.payload?.berthTypes.find((type) => type.id === berth.berthTypeId)?.photos ?? [];
  }

  private berthWord(capital = false): string {
    const word = this.payload?.property.berthLabel || 'Berth';
    return capital ? word : word.toLowerCase();
  }

  // ── trip (holds) ────────────────────────────────────────────────────────

  private async toggleTrip(berth: Berth, button: HTMLButtonElement): Promise<void> {
    button.disabled = true;
    try {
      if (this.cart.includes(berth.id)) {
        // Releasing is per-session; re-hold the rest of the trip.
        this.cart = this.cart.filter((id) => id !== berth.id);
        await this.api('DELETE', `holds/session?session_key=${encodeURIComponent(this.session)}`);
        for (const id of this.cart) {
          await this.api('POST', 'holds', {
            property_id: this.boot.propertyId,
            berth_id: id,
            arrival: this.s.arrival,
            departure: this.s.departure,
            session_key: this.session,
            ...this.boatParams(),
          });
        }
      } else if (this.byType(berth)) {
        // The server picks a free berth of the type — this one if the guest
        // clicked it and it is still free, else the best fit.
        const hold = await this.api<{ berth_id: number }>('POST', 'holds', {
          property_id: this.boot.propertyId,
          berth_type_id: berth.berthTypeId,
          ...(this.anyOfType ? {} : { berth_id: berth.id }),
          arrival: this.s.arrival,
          departure: this.s.departure,
          session_key: this.session,
          ...this.boatParams(),
        });
        this.cart.push(hold.berth_id);
        if (hold.berth_id !== berth.id) this.s.sel = hold.berth_id;
      } else {
        await this.api('POST', 'holds', {
          property_id: this.boot.propertyId,
          berth_id: berth.id,
          arrival: this.s.arrival,
          departure: this.s.departure,
          session_key: this.session,
          ...this.boatParams(),
        });
        this.cart.push(berth.id);
      }
      this.showError('');
    } catch (e) {
      this.showError(e instanceof Error ? e.message : String(e));
    } finally {
      button.disabled = false;
    }
    const cartCount = this.root.querySelector('[data-cmr="cartCount"]');
    if (cartCount) cartCount.textContent = String(this.cart.length);
    // A hold changes what is left, so every cached window is now stale.
    this.calendar?.invalidate();
    this.stripCache.clear();
    this.paint();
    this.renderPanel();
    this.renderTripBar();
  }

  /**
   * Puts the trip back after a reload.
   *
   * The cart lives in memory, but the HOLDS live server-side for their
   * full TTL — so a refresh used to strand the guest with berths that
   * were held for them, invisible to them, and unavailable to everyone
   * else until they expired. The server is the authority here: local
   * storage could resurrect a trip whose holds have long since lapsed.
   *
   * Only holds matching the dates ON SCREEN are restored, because that is
   * what checkout would book; a hold for another range is not this trip.
   */
  private async restoreTrip(): Promise<void> {
    if (this.cart.length > 0 || !this.payload) return;
    try {
      const query = new URLSearchParams({
        session_key: this.session,
        property_id: String(this.boot.propertyId),
      });
      const { holds } = await this.api<{ holds: Array<{ berth_id: number; arrival: string; departure: string }> }>(
        'GET',
        `holds/session?${query.toString()}`,
      );
      const recovered = holds
        .filter((h) => h.arrival === this.s.arrival && h.departure === this.s.departure)
        .map((h) => h.berth_id)
        .filter((id) => this.payload?.berths.some((p) => p.id === id));
      if (recovered.length === 0) return;

      this.cart = recovered;
      const cartCount = this.root.querySelector('[data-cmr="cartCount"]');
      if (cartCount) cartCount.textContent = String(this.cart.length);
      this.paint();
      this.renderPanel();
      this.renderTripBar();
    } catch {
      // Recovery is a convenience; never let it block the map.
    }
  }

  // ── trip bar ────────────────────────────────────────────────────────────

  /**
   * What the trip costs right now, from pricing already in the payload — the
   * same lines the checkout view totals when it renders, so the summary the
   * guest needs BEFORE they get there costs no request.
   */
  private tripSummary(): { count: number; total: number; currency: string } {
    const payload = this.payload;
    let total = 0;
    for (const id of this.cart) {
      const berth = payload?.berths.find((p) => p.id === id);
      if (!berth) continue;
      total += this.pricingOf(berth)?.total ?? 0;
    }
    return { count: this.cart.length, total, currency: payload?.property.currency ?? 'USD' };
  }

  /**
   * The docked summary bar: the way OUT of browsing and into checkout.
   *
   * Before this existed the only route to checkout was the count chip up in
   * the brandbar — the guest had just acted at the bottom of the panel and
   * had to hunt to the top of the card to continue. The bar follows them
   * across map and list view instead, and is simply absent when the trip is
   * empty or they are already checking out.
   */
  private renderTripBar(): void {
    const bar = this.root.querySelector<HTMLElement>('[data-cmr="tripbar"]');
    if (!bar) return;

    const { count, total, currency } = this.tripSummary();
    const hide = count === 0 || this.s.view === 'checkout';
    bar.hidden = hide;

    // The count chip is decoration until there is something in the trip.
    const chip = this.root.querySelector<HTMLButtonElement>('[data-cmr="cartBtn"]');
    if (chip) chip.disabled = count === 0;

    if (hide) return;

    const nights = this.nights();
    const sum = this.root.querySelector('[data-cmr="tripbarTotal"]');
    const sub = this.root.querySelector('[data-cmr="tripbarSub"]');
    if (sum) sum.textContent = money(total, currency);
    if (sub) {
      sub.textContent = (nights === 1 ? t('%1$s selected · %2$s night') : t('%1$s selected · %2$s nights'))
        .replace('%1$s', String(count))
        .replace('%2$s', String(nights));
    }
  }

  // ── list view ───────────────────────────────────────────────────────────

  private renderList(): void {
    if (!this.payload) return;
    const host = this.q<HTMLElement>('[data-cmr="rows"]');
    const bookable = this.payload.berths.filter((p) => this.bookable(p));
    if (bookable.length === 0) {
      host.innerHTML = `<div class="cmr-empty-note">${esc(t('Nothing matches these filters for the chosen dates. Try relaxing boat size or services.'))}</div>`;
      return;
    }
    // Book-by-type types list ONCE, with how many are free: the guest books
    // the type, so a row per berth would be a choice they do not have.
    const shownTypes = new Set<number>();
    host.innerHTML = bookable
      .filter((berth) => {
        if (!this.byType(berth)) return true;
        if (shownTypes.has(berth.berthTypeId)) return false;
        shownTypes.add(berth.berthTypeId);
        return true;
      })
      .map((berth) => {
        const pricing = this.pricingOf(berth);
        const typeRow = this.byType(berth);
        const free = typeRow ? bookable.filter((p) => p.berthTypeId === berth.berthTypeId).length : 0;
        const bits: string[] = [];
        if (berth.amps) bits.push(`${berth.amps}A`);
        if (berth.maxVesselLength) bits.push(this.tl('up to %s m').replace('%s', String(this.shown(berth.maxVesselLength))));
        bits.push(...berth.hookups.map((service) => this.serviceLabel(service)));
        const price = pricing?.total !== undefined
          ? `<span class="cmr-n">${esc(money(pricing.total, pricing.currency ?? 'USD'))}</span><br><span class="cmr-s">${esc(t('total incl. tax'))}</span>`
          : `<span class="cmr-s">${esc(pricing?.message ?? '')}</span>`;
        const first = this.typePhotos(berth)[0];
        const thumb = first ? `<span class="cmr-thumb"><img src="${esc(first.url)}" alt="" loading="lazy" /></span>` : '';
        const label = typeRow ? esc(t('%s free').replace('%s', String(free))) : esc(berth.code);
        return `<button class="cmr-row${first ? ' cmr-has-thumb' : ''}" type="button" data-id="${berth.id}"${typeRow ? ' data-any="1"' : ''}>
          ${thumb}<span><h4>${esc(berth.typeName)} <span class="cmr-code">${label}</span></h4>
          <span class="cmr-sub">${esc(t('Up to %s on board').replace('%s', String(berth.sleeps)))} · ${bits.map(esc).join(' · ')}</span></span>
          <span class="cmr-price">${price}</span>
        </button>`;
      })
      .join('');
    host.querySelectorAll<HTMLButtonElement>('.cmr-row').forEach((row) => {
      row.addEventListener('click', () => {
        this.setView('map');
        this.select(parseInt(row.dataset.id ?? '0', 10), row.dataset.any === '1');
      });
    });
  }

  /** Where "back" goes: the map, or the list when this map has none. */
  private browseView(): 'map' | 'list' {
    return this.ui.map ? 'map' : 'list';
  }

  private setView(view: 'map' | 'list' | 'checkout'): void {
    this.s.view = view;
    this.q<HTMLElement>('[data-cmr="stage"]').classList.toggle('cmr-off', view !== 'map');
    this.q<HTMLElement>('[data-cmr="listwrap"]').classList.toggle('cmr-on', view === 'list');
    const checkout = this.q<HTMLElement>('[data-cmr="checkout"]');
    checkout.hidden = view !== 'checkout';
    if (view === 'checkout') this.renderCheckout();
    this.renderTripBar();
    if (view === 'checkout') {
      /*
       * Checkout replaces the stage in place, so a guest arriving from the
       * docked bar — after scrolling down the map — would land halfway
       * down the form. Scroll AFTER the bar has retired and the stage has
       * collapsed, on the next frame: measuring before those land aims at
       * a position that no longer exists once they do.
       */
      const target = this.q<HTMLElement>('[data-cmr="checkout"]');
      window.requestAnimationFrame(() => {
        target.scrollIntoView({ block: 'start', behavior: 'auto' });
      });
    }
    this.root.querySelectorAll('[data-view]').forEach((b) => {
      b.setAttribute('aria-pressed', String((b as HTMLElement).dataset.view === view));
    });
    this.writeURL();
  }

  // ── checkout ────────────────────────────────────────────────────────────

  private methodLabel(method: string): string {
    return method === 'onsite' ? t('Pay on arrival') : method;
  }

  private renderCheckout(): void {
    const host = this.q<HTMLElement>('[data-cmr="checkout"]');
    const payload = this.payload;
    if (!payload || this.cart.length === 0) {
      host.innerHTML = `<div class="cmr-empty-note">${esc(t('Your trip is empty — add a berth from the map first.'))}</div>`;
      return;
    }
    const methods = payload.checkout?.methods ?? [];

    host.innerHTML = `
      <div class="cmr-co-inner">
        <button type="button" class="cmr-co-back" data-cmr="coBack">&#8592; ${esc(t('Back to the map'))}</button>
        <h3>${esc(t('Your trip'))}</h3>
        <table class="cmr-co-table"><tbody data-cmr="coRows"></tbody>
          <tfoot><tr><td colspan="2">${esc(t('Total incl. tax'))}</td><td data-cmr="coTotal"></td></tr></tfoot></table>
        <p class="cmr-co-note" data-cmr="coNote" hidden></p>
        ${this.extrasBlock()}
        <div class="cmr-co-grid">
          <label>${esc(t('Name'))}<input type="text" data-cmr="coName" autocomplete="name" required></label>
          <label>${esc(t('Email'))}<input type="email" data-cmr="coEmail" autocomplete="email" required></label>
          ${this.detailField('phone', t('Phone'), '<input type="tel" data-cmr="coPhone" autocomplete="tel"%s>')}
          <label>${esc(t('Boat name'))} <span class="cmr-co-opt">${esc(t('(optional)'))}</span><input type="text" data-cmr="coBoatName" maxlength="120"></label>
          <label>${esc(t('Boat registration'))} <span class="cmr-co-opt">${esc(t('(optional)'))}</span><input type="text" data-cmr="coBoatReg" maxlength="60"></label>
          ${this.detailField('vehicle', t('Vehicle registration'), `<input type="text" data-cmr="coVehicle" placeholder="${esc(t('Every vehicle, separated by commas'))}"%s>`)}
          ${this.detailField('arrivalTime', t('Expected arrival time'), '<input type="time" data-cmr="coArrival"%s>')}
        </div>
        ${this.detailField('notes', t('Special requests'), '<textarea data-cmr="coNotes" rows="3" maxlength="1000"%s></textarea>', 'cmr-co-wide')}
        ${this.termsField()}
        <input type="text" name="website" data-cmr="coWebsite" tabindex="-1" autocomplete="off" aria-hidden="true" class="cmr-hp">
        <div class="cmr-co-methods" role="radiogroup" aria-label="${esc(t('Payment method'))}">
          ${methods
            .map(
              (m, i) =>
                `<label class="cmr-co-method"><input type="radio" name="cmr-method" value="${esc(m)}"${i === 0 ? ' checked' : ''}>${esc(this.methodLabel(m))}</label>`,
            )
            .join('')}
        </div>
        <div class="cmr-error" data-cmr="coError" hidden></div>
        <button type="button" class="cmr-addbtn" data-cmr="coSubmit"${methods.length === 0 ? ' disabled' : ''}>
          ${methods.length === 0 ? esc(t('Online booking is not available')) : esc(t('Complete booking'))}
        </button>
      </div>`;

    this.q<HTMLButtonElement>('[data-cmr="coBack"]').addEventListener('click', () => this.setView(this.browseView()));
    const submit = this.q<HTMLButtonElement>('[data-cmr="coSubmit"]');
    submit.addEventListener('click', () => void this.submitCheckout(submit));
    this.bindExtras();
    void this.refreshCheckout();
  }

  /** Wires the add-on controls (re-run whenever the add-ons re-render). */
  private bindExtras(): void {
    this.root.querySelectorAll<HTMLInputElement | HTMLSelectElement>('[data-cmr-extra]').forEach((control) => {
      control.addEventListener('change', () => {
        const key = `${control.dataset.cmrBerth ?? '0'}:${control.dataset.cmrExtra ?? '0'}`;
        const quantity = control instanceof HTMLInputElement ? (control.checked ? 1 : 0) : parseInt(control.value, 10) || 0;
        if (quantity > 0) this.extras[key] = quantity;
        else delete this.extras[key];
        // Shared stock: another berth's pick changes what this one may take.
        const block = this.root.querySelector('.cmr-co-extras');
        if (block && this.cart.length > 1) {
          block.outerHTML = this.extrasBlock();
          this.bindExtras();
        }
        void this.refreshCheckout();
      });
    });
  }

  private fieldMode(key: 'phone' | 'vehicle' | 'arrivalTime' | 'notes'): FieldMode {
    return this.payload?.checkout?.fields?.[key] ?? 'off';
  }

  /**
   * One operator-configured detail field, or nothing when it is off.
   * `control` carries a %s where the required attribute goes. Optional
   * fields say so in the label, so no field is a guess.
   */
  private detailField(key: 'phone' | 'vehicle' | 'arrivalTime' | 'notes', label: string, control: string, cls = ''): string {
    const mode = this.fieldMode(key);
    if (mode === 'off') return '';
    const suffix = mode === 'optional' ? ` <span class="cmr-co-opt">${esc(t('(optional)'))}</span>` : '';
    return `<label${cls ? ` class="${cls}"` : ''}>${esc(label)}${suffix}${control.replace('%s', mode === 'required' ? ' required' : '')}</label>`;
  }

  private termsField(): string {
    const fields = this.payload?.checkout?.fields;
    if (fields?.terms !== 'required') return '';
    const words = esc(t('terms and conditions'));
    const link = fields.termsUrl ? `<a href="${esc(fields.termsUrl)}" target="_blank" rel="noopener">${words}</a>` : words;
    return `<label class="cmr-co-terms"><input type="checkbox" data-cmr="coTerms"> <span>${esc(t('I accept the %s.')).replace('%s', link)}</span></label>`;
  }

  /**
   * Extras on offer for one berth of the trip, each with the most the guest
   * may still pick for it: the tighter of what these dates have left (minus
   * what the trip's OTHER berths already took of it), the berth type's own
   * cap, and 10. Sold-out ones stay listed at 0 so the guest knows.
   */
  private offeredExtras(berthId: number): Array<{ extra: Extra; max: number }> {
    const typeId = this.payload?.berths.find((p) => p.id === berthId)?.berthTypeId ?? 0;
    const out: Array<{ extra: Extra; max: number }> = [];
    for (const extra of this.payload?.extras ?? []) {
      if (extra.stock === 0) continue;
      let cap: number | null = null;
      if (extra.berthTypes !== null) {
        if (!(String(typeId) in extra.berthTypes)) continue;
        cap = extra.berthTypes[String(typeId)];
      }
      let left = extra.left ?? extra.stock ?? 10;
      if (extra.left !== null || extra.stock !== null) {
        for (const other of this.cart) {
          if (other !== berthId) left -= this.extras[`${other}:${extra.id}`] ?? 0;
        }
      }
      out.push({ extra, max: Math.max(0, Math.min(10, left, cap ?? 10)) });
    }
    return out;
  }

  /**
   * The add-ons, per berth of the trip: a checkbox for per-person extras
   * (the server counts the party), a quantity for the rest. A one-berth
   * trip gets one plain list; a larger trip one list per berth, so a group
   * can take a car on each berth and a dog on one.
   */
  private extrasBlock(): string {
    if ((this.payload?.extras ?? []).filter((x) => x.stock !== 0).length === 0) return '';
    const suffix: Record<Extra['pricingMode'], string> = {
      per_stay: t('per stay'),
      per_night: t('per night'),
      per_person: t('per person'),
      per_person_night: t('per person per night'),
    };
    const currency = this.payload?.property.currency ?? 'USD';
    const multi = this.cart.length > 1;
    const sections = this.cart
      .map((berthId) => {
        const offered = this.offeredExtras(berthId);
        if (offered.length === 0) return '';
        const rows = offered
          .map(({ extra: x, max }) => {
            const key = `${berthId}:${x.id}`;
            // A pick made before another berth took some may now exceed it.
            if ((this.extras[key] ?? 0) > max) this.extras[key] = max;
            const chosen = this.extras[key] ?? 0;
            const scarce = x.left !== null && x.left > 0 && x.left <= 3 ? ` · ${esc(t('only %s left').replace('%s', String(x.left)))}` : '';
            const price = `<small>${esc(money(x.price, currency))} ${esc(suffix[x.pricingMode] ?? '')}${scarce}</small>`;
            const attrs = `data-cmr-extra="${x.id}" data-cmr-berth="${berthId}"`;
            if (max === 0 && chosen === 0) {
              delete this.extras[key];
              return `<div class="cmr-co-extra cmr-co-soldout"><span class="cmr-co-xname">${esc(x.name)}${price}</span><span>${esc(t('Sold out for your dates'))}</span></div>`;
            }
            if (x.pricingMode === 'per_person' || x.pricingMode === 'per_person_night') {
              return `<label class="cmr-co-extra"><span class="cmr-co-xname">${esc(x.name)}${price}</span><input type="checkbox" ${attrs}${chosen > 0 ? ' checked' : ''}></label>`;
            }
            const options = Array.from({ length: max + 1 }, (_, n) => `<option value="${n}"${n === chosen ? ' selected' : ''}>${n}</option>`).join('');
            return `<label class="cmr-co-extra"><span class="cmr-co-xname">${esc(x.name)}${price}</span><select ${attrs}>${options}</select></label>`;
          })
          .join('');
        const berth = this.payload?.berths.find((p) => p.id === berthId);
        const heading = multi && berth ? `<h5>${esc(t('For %s').replace('%s', `${berth.code} · ${berth.typeName}`))}</h5>` : '';
        return `${heading}${rows}`;
      })
      .join('');
    return sections === '' ? '' : `<div class="cmr-co-extras"><h4>${esc(t('Add-ons'))}</h4>${sections}</div>`;
  }

  /** What checkout sends: quantities only, each naming its berth. */
  private chosenExtras(): Array<{ id: number; quantity: number; berth_id: number }> {
    const out: Array<{ id: number; quantity: number; berth_id: number }> = [];
    for (const berthId of this.cart) {
      for (const { extra } of this.offeredExtras(berthId)) {
        const quantity = this.extras[`${berthId}:${extra.id}`] ?? 0;
        if (quantity > 0) out.push({ id: extra.id, quantity, berth_id: berthId });
      }
    }
    return out;
  }

  /**
   * Fills the trip table. Lodging comes from the payload's per-type pricing
   * as before; each berth WITH extras is re-priced by POST /quotes — the
   * engine checkout books with — so the total shown is the total charged,
   * tax on the extras included.
   */
  private async refreshCheckout(): Promise<void> {
    const payload = this.payload;
    const body = this.root.querySelector<HTMLElement>('[data-cmr="coRows"]');
    const totalCell = this.root.querySelector<HTMLElement>('[data-cmr="coTotal"]');
    const submit = this.root.querySelector<HTMLButtonElement>('[data-cmr="coSubmit"]');
    const errBox = this.root.querySelector<HTMLElement>('[data-cmr="coError"]');
    if (!payload || !body || !totalCell) return;

    const currency = payload.property.currency;
    const nights = this.nights();
    const multi = this.cart.length > 1;
    let base = 0;
    let onArrival = 0;
    const lines: string[] = [];
    for (const id of this.cart) {
      const berth = payload.berths.find((p) => p.id === id);
      if (!berth) continue;
      const pricing = this.pricingOf(berth);
      const line = pricing?.total ?? 0;
      base += line;
      if (pricing?.touristTax && !pricing.touristTax.includedInTotal) onArrival += pricing.touristTax.amount;
      const what = this.byType(berth)
        ? `${esc(berth.typeName)} · ${esc(t('berth %s (may change)').replace('%s', berth.code))}`
        : `${esc(berth.code)} · ${esc(berth.typeName)}`;
      lines.push(`<tr><td>${what}</td><td>${esc(this.s.arrival)} → ${esc(this.s.departure)} (${nights}n)</td><td>${esc(money(line, currency))}</td></tr>`);
    }

    const note = this.root.querySelector<HTMLElement>('[data-cmr="coNote"]');
    if (note) {
      note.hidden = onArrival <= 0;
      note.innerHTML = onArrival > 0 ? t('%s tourist tax will be collected on arrival.').replace('%s', esc(money(onArrival, currency))) : '';
    }

    // Guards against an older quote landing after a newer choice.
    const seq = ++this.extrasQuoteSeq;
    const chosen = this.chosenExtras();
    let total = base;
    let failed = false;
    if (chosen.length > 0) {
      body.innerHTML = lines.join('');
      totalCell.textContent = '…';
      if (submit) submit.disabled = true;
      try {
        const withExtras = [...new Set(chosen.map((x) => x.berth_id))];
        const quotes = await Promise.all(
          withExtras.map((berthId) => {
            const berth = payload.berths.find((p) => p.id === berthId);
            return this.api<ExtrasQuote>('POST', 'quotes', {
              property_id: this.boot.propertyId,
              berth_type_id: berth?.berthTypeId,
              berth_id: berthId,
              ...this.boatParams(),
              arrival: this.s.arrival,
              departure: this.s.departure,
              adults: this.s.adults,
              children: this.s.children,
              extras: chosen.filter((x) => x.berth_id === berthId).map(({ id, quantity }) => ({ id, quantity })),
            }).then((quote) => ({ berth, quote }));
          }),
        );
        if (seq !== this.extrasQuoteSeq) return;
        let tax = 0;
        for (const { berth, quote } of quotes) {
          const lodging = berth ? (this.pricingOf(berth)?.total ?? 0) : 0;
          let extrasSum = 0;
          for (const x of quote.extras) {
            extrasSum += x.total;
            const label = multi && berth ? `${x.name} (${berth.code})` : x.name;
            lines.push(`<tr><td>${esc(label)}</td><td>× ${x.quantity}</td><td>${esc(money(x.total, currency))}</td></tr>`);
          }
          // This berth's quote replaces its lodging-only price; what is left
          // over after lodging (which already includes its tax) and the
          // extras is the tax the extras attract.
          total += quote.total - lodging;
          tax += quote.total - lodging - extrasSum;
        }
        tax = Math.round(tax * 100) / 100;
        if (Math.abs(tax) >= 0.01) lines.push(`<tr><td>${esc(t('Tax on add-ons'))}</td><td></td><td>${esc(money(tax, currency))}</td></tr>`);
        if (errBox) errBox.hidden = true;
      } catch (e) {
        if (seq !== this.extrasQuoteSeq) return;
        failed = true;
        if (errBox) {
          errBox.hidden = false;
          errBox.textContent = e instanceof Error ? e.message : String(e);
        }
      }
    } else if (errBox) {
      errBox.hidden = true;
    }

    body.innerHTML = lines.join('');
    totalCell.textContent = money(total, currency);
    if (submit) submit.disabled = failed || (payload.checkout?.methods ?? []).length === 0;
  }

  private async submitCheckout(button: HTMLButtonElement): Promise<void> {
    const payload = this.payload;
    if (!payload) return;
    const name = this.q<HTMLInputElement>('[data-cmr="coName"]').value.trim();
    const email = this.q<HTMLInputElement>('[data-cmr="coEmail"]').value.trim();
    const method = (this.root.querySelector('input[name="cmr-method"]:checked') as HTMLInputElement | null)?.value ?? '';
    const errBox = this.q<HTMLElement>('[data-cmr="coError"]');
    errBox.hidden = true;
    if (name === '' || email === '' || !email.includes('@')) {
      errBox.hidden = false;
      errBox.textContent = t('Please fill in your name and a valid email.');
      return;
    }
    const value = (selector: string): string => this.root.querySelector<HTMLInputElement | HTMLTextAreaElement>(selector)?.value.trim() ?? '';
    const details = {
      guest_phone: value('[data-cmr="coPhone"]'),
      vehicle_reg: value('[data-cmr="coVehicle"]'),
      arrival_time: value('[data-cmr="coArrival"]'),
      guest_notes: value('[data-cmr="coNotes"]'),
    };
    const required: Array<['phone' | 'vehicle' | 'arrivalTime' | 'notes', string]> = [
      ['phone', details.guest_phone],
      ['vehicle', details.vehicle_reg],
      ['arrivalTime', details.arrival_time],
      ['notes', details.guest_notes],
    ];
    if (required.some(([key, v]) => this.fieldMode(key) === 'required' && v === '')) {
      errBox.hidden = false;
      errBox.textContent = t('Please fill in all required fields.');
      return;
    }
    const terms = this.root.querySelector<HTMLInputElement>('[data-cmr="coTerms"]');
    if (terms && !terms.checked) {
      errBox.hidden = false;
      errBox.textContent = t('Please accept the terms and conditions.');
      return;
    }
    button.disabled = true;
    try {
      const result = await this.api<CheckoutResult>('POST', 'checkout', {
        property_id: this.boot.propertyId,
        method,
        items: this.cart.map((id) => ({ berth_id: id, arrival: this.s.arrival, departure: this.s.departure })),
        adults: this.s.adults,
        children: this.s.children,
        extras: this.chosenExtras(),
        guest_name: name,
        guest_email: email,
        ...details,
        ...this.boatParams(),
        vessel_name: value('[data-cmr="coBoatName"]'),
        vessel_registration: value('[data-cmr="coBoatReg"]'),
        terms_accepted: terms?.checked ?? false,
        session_key: this.session,
        formToken: payload.checkout?.formToken ?? '',
        website: this.q<HTMLInputElement>('[data-cmr="coWebsite"]').value,
      });
      // Confirmed immediately.
      this.cart = [];
      this.extras = {};
      const cartCount = this.root.querySelector('[data-cmr="cartCount"]');
      if (cartCount) cartCount.textContent = '0';
      this.renderTripBar();
      this.banner('ok', t('Booking confirmed — your reference is %1$s. Total %2$s, payable on arrival.').replace('%1$s', `<b>${esc(result.ref)}</b>`).replace('%2$s', esc(money(result.total, result.currency))));
      this.setView(this.browseView());
      /*
       * The confirmation sits above the map, while a guest on a phone is
       * still scrolled down where the checkout was. Without this they stay
       * there, looking at their berth now marked as occupied. Next frame for
       * the same reason as the scroll into checkout: the stage must land first.
       */
      const confirmation = this.q<HTMLElement>('[data-cmr="banner"]');
      window.requestAnimationFrame(() => {
        confirmation.scrollIntoView({ block: 'start', behavior: 'auto' });
      });
      void this.refetch();
    } catch (e) {
      errBox.hidden = false;
      errBox.textContent = e instanceof Error ? e.message : String(e);
      button.disabled = false;
    }
  }


  private setTitle(): void {
    const title = this.root.querySelector('[data-cmr="title"]');
    if (title && this.payload) title.innerHTML = `${esc(this.payload.property.name)} <span>· ${t('Book your %s').replace('%s', esc(this.berthWord()))}</span>`;
  }
}

// ── mount every shortcode root on the page ────────────────────────────────

function mountAll(): void {
  document.querySelectorAll<HTMLElement>('.cmr-map-root').forEach((root) => {
    if (root.dataset.cmrMounted) return;
    root.dataset.cmrMounted = '1';
    try {
      const boot = JSON.parse(root.dataset.cmrMap ?? '{}') as Boot;
      if (!boot.restUrl || !boot.propertyId) return;
      if (boot.i18n) I18N = boot.i18n;
      new MarinaMapApp(root, boot);
    } catch {
      /* malformed boot config — leave the root empty */
    }
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mountAll);
} else {
  mountAll();
}
