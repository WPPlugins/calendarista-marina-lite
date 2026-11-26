/** API models, mirroring the REST presenters one-to-one. */

export interface Property {
  id: number;
  name: string;
  timezone: string;
  currency: string;
  berthLabel: string;
  /** What lengths are shown and priced in; storage is always metres. */
  lengthUnit: 'm' | 'ft';
  address: string;
  tax: { rate: number; mode: 'exclusive' | 'inclusive' } | null;
  berthCount: number;
}

export interface BerthTypePhoto {
  id: number;
  url: string;
}

export interface BerthType {
  id: number;
  propertyId: number;
  name: string;
  slug: string;
  baseOccupancy: number;
  maxOccupancy: number;
  sortOrder: number;
  berthCount: number;
  planCount: number;
  photos: BerthTypePhoto[];
  /** Operator override; '' means the automatic colour below is in use. */
  color: string;
  defaultColor: string;
  /** 'berth' = guests book a specific berth; 'type' = the marina assigns one. */
  bookingMode: 'berth' | 'type';
}

export type Hookup = 'electric' | 'water' | 'sewer' | 'cable' | 'wifi';

export interface Berth {
  id: number;
  propertyId: number;
  berthTypeId: number;
  typeName: string;
  code: string;
  status: 'active' | 'blocked' | 'retired';
  maxVesselLength: number | null;
  maxBeam: number | null;
  depth: number | null;
  amps: number | null;
  hookups: Hookup[];
  orientation: string;
  petsOk: boolean;
  isAccessible: boolean;
  sortOrder: number;
}


export interface RatePlan {
  id: number;
  propertyId: number;
  berthTypeId: number;
  typeName: string;
  name: string;
  pricingBasis: 'flat' | 'per_length';
  chargeBerthLength: boolean;
  minLength: number | null;
  multihullPct: number | null;
  ruleCount: number;
  tierCount: number;
}

export interface RateRule {
  id: number;
  dateFrom: string;
  dateTo: string;
  days: number[];
  arrivalDays: number[];
  minStay: number | null;
  maxStay: number | null;
  price: number;
  extraAdult: number;
  extraChild: number;
  priority: number;
  /** A length band in metres: over lengthFrom, up to and including lengthTo. */
  lengthFrom: number | null;
  lengthTo: number | null;
}

export interface LosTier {
  id: number;
  minNights: number;
  mode: 'percent_discount' | 'flat_discount' | 'nightly_override';
  amount: number;
}

export interface Extra {
  id: number;
  propertyId: number;
  name: string;
  pricingMode: 'per_stay' | 'per_night' | 'per_person' | 'per_person_night';
  price: number;
  stock: number | null;
  sortOrder: number;
  /** null = offered on every berth type. */
  berthTypes: Array<{ berthTypeId: number; maxQuantity: number | null }> | null;
}

/** The boat on a booking. Lengths are metres; null = not recorded. */
export interface VesselRecord {
  length: number | null;
  beam: number | null;
  draft: number | null;
  type: '' | 'sail' | 'motor' | 'multihull';
  name: string;
  registration: string;
}

export interface Reservation {
  id: number;
  ref: string;
  status: string;
  arrival: string;
  departure: string;
  adults: number;
  children: number;
  pets: number;
  source: string;
  currency: string;
  total: number;
  balance: number;
  guestName: string;
  guestEmail: string;
  berthCodes: string;
  /** Booked by type and the berth not yet confirmed by staff. */
  provisional: boolean;
  createdAt: string;
  vessel: VesselRecord | null;
  guestPhone: string;
  vehicleReg: string;
  arrivalTime: string;
  guestNotes: string;
  termsAcceptedAt: string;
}

/** The checkout's extra guest details, as the REST layer presents them. */
export interface GuestDetails {
  guestPhone: string;
  vehicleReg: string;
  arrivalTime: string;
  guestNotes: string;
}

export interface ReservationPage {
  items: Reservation[];
  total: number;
  page: number;
}

export interface Quote {
  currency: string;
  nights: number;
  nightly: Array<{ night: string; price: number; occupancy: number; total: number }>;
  lodging_subtotal: number;
  los: { mode: string; amount: number; adjustment: number } | null;
  lodging_total: number;
  extras: Array<{ id: number; name: string; quantity: number; unit_price: number; total: number }>;
  extras_total: number;
  subtotal: number;
  tax: { rate: number; mode: string; amount: number } | null;
  total: number;
  due_now: number;
  balance: number;
  rate_plan_id: number;
}

export interface DashboardRow {
  id: number;
  ref: string;
  status: string;
  arrival: string;
  departure: string;
  guestName: string;
  party: number;
  berthCodes: string;
  total: number;
}

export interface Dashboard {
  today: string;
  counts: {
    berthsActive: number;
    berthsTotal: number;
    arrivals: number;
    departures: number;
    inHouse: number;
    liveHolds: number;
  };
  occupiedTonight: number;
  occupancySeries: Array<{ date: string; occupied: number }>;
  revenueSeries: Array<{ month: string; total: number }>;
  arrivalsToday: DashboardRow[];
  departuresToday: DashboardRow[];
}

export type MapTheme = 'auto' | 'light' | 'dark';

export type FieldMode = 'off' | 'optional' | 'required';

export interface CheckoutFields {
  phone: FieldMode;
  vehicle: FieldMode;
  arrivalTime: FieldMode;
  notes: FieldMode;
  terms: 'off' | 'required';
  termsUrl: string;
}

export interface Settings {
  general: { accessRoles: string[]; berthLabel: string; accentColor: string; mapTheme: MapTheme; checkoutFields: CheckoutFields };
  availableRoles: Array<{ key: string; label: string }>;
  canEdit: boolean;
}

export interface ChecklistStep {
  key: 'marina' | 'berths' | 'prices' | 'page' | 'test' | 'plan'
  done: boolean;
  optional: boolean;
  detail?: number;
}

export interface Checklist {
  steps: ChecklistStep[];
  ready: boolean;
  hidden: boolean;
  /** The Saltmere demo marina: the Dashboard shows the demo card instead. */
  demo: boolean;
  page: { published: boolean; id: number; status: string; viewUrl: string; editUrl: string };
}
