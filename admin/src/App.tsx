import { createContext, useContext, useEffect, useMemo, useState, type ComponentType } from 'react';
import { Badge, Box, Burger, Button, Flex, Group, Loader, NavLink, Paper, Select, Text, ThemeIcon, Title } from '@mantine/core';
import {
  IconAdjustments,
  IconCalendarCheck,
  IconCalendarOff,
  IconCalendarShare,
  IconInfoCircle,
  IconLayoutDashboard,
  IconLifebuoy,
  IconMail,
  IconMap2,
  IconMapPin,
  IconPackage,
  IconShieldCheck,
  IconTag,
  IconAnchor,
  IconSailboat,
  IconCategory2,
  IconWand,
  IconHelpCircle,
  IconEye,
  IconSparkles,
  type Icon,
} from '@tabler/icons-react';
import { __ } from '@wordpress/i18n';
import { api, bootConfig } from './api';
import type { Property } from './types';
import { guestPreviewUrl, useLoad } from './ui';
import Dashboard from './screens/Dashboard';
import Reservations from './screens/Reservations';
import Properties from './screens/Properties';
import BerthTypes from './screens/BerthTypes';
import Berths from './screens/Berths';
import Rates from './screens/Rates';
import MarinaMap from './screens/MarinaMap';
import Extras from './screens/Extras';
import Emails from './screens/Emails';
import Channels from './screens/Channels';
import Closures from './screens/Closures';
import TouristTax from './screens/TouristTax';
import Settings from './screens/Settings';
import SupportLite from './screens/SupportLite';
import Upgrade from './screens/Upgrade';
import About from './screens/About';
import Setup from './screens/Setup';
import Help from './screens/Help';
import ScreenIntro from './help/ScreenIntro';

/**
 * Most screens are scoped to one marina. The selection lives here (and in
 * localStorage) so switching property re-filters every screen at once.
 * propertyId === 0 means "no property yet" — screens then show onboarding.
 */
interface PropertyContextValue {
  properties: Property[];
  propertyId: number;
  property: Property | null;
  setPropertyId: (id: number) => void;
  reloadProperties: () => void;
}

const PropertyContext = createContext<PropertyContextValue | null>(null);

export function useProperties(): PropertyContextValue {
  const value = useContext(PropertyContext);
  if (!value) throw new Error('PropertyContext missing');
  return value;
}

/** The configured display label for a bookable spot ("Site", "Piazzola"…). */
export function useBerthLabel(): string {
  const { property } = useProperties();
  const fallback = bootConfig().berthLabel || wp.i18n.__('Berth', 'calendarista-marina-lite');
  return property?.berthLabel || fallback;
}

/**
 * Heading form of the label. English can't be pluralised by appending "s"
 * (Berth→Berths), and custom labels can be any language — so the default
 * gets a real plural translation and a custom label is used verbatim.
 */
export function useBerthLabelPlural(): string {
  const { property } = useProperties();
  const custom = property?.berthLabel || bootConfig().berthLabel;
  return custom || wp.i18n.__('Berths', 'calendarista-marina-lite');
}

const SCREENS: Array<{ key: string; label: () => string; component: ComponentType; icon: Icon }> = [
  { key: 'dashboard', label: () => wp.i18n.__('Dashboard', 'calendarista-marina-lite'), component: Dashboard, icon: IconLayoutDashboard },
  { key: 'setup', label: () => wp.i18n.__('Setup wizard', 'calendarista-marina-lite'), component: Setup, icon: IconWand },
  { key: 'reservations', label: () => wp.i18n.__('Reservations', 'calendarista-marina-lite'), component: Reservations, icon: IconCalendarCheck },
  { key: 'properties', label: () => wp.i18n.__('Marinas', 'calendarista-marina-lite'), component: Properties, icon: IconSailboat },
  { key: 'berth-types', label: () => wp.i18n.__('Berth types', 'calendarista-marina-lite'), component: BerthTypes, icon: IconCategory2 },
  { key: 'berths', label: () => wp.i18n.__('Berths', 'calendarista-marina-lite'), component: Berths, icon: IconMapPin },
  { key: 'marina-map', label: () => wp.i18n.__('Marina map', 'calendarista-marina-lite'), component: MarinaMap, icon: IconMap2 },
  { key: 'rates', label: () => wp.i18n.__('Rates', 'calendarista-marina-lite'), component: Rates, icon: IconTag },
  { key: 'channels', label: () => wp.i18n.__('Channels', 'calendarista-marina-lite'), component: Channels, icon: IconCalendarShare },
  { key: 'closures', label: () => wp.i18n.__('Closed days', 'calendarista-marina-lite'), component: Closures, icon: IconCalendarOff },
  { key: 'extras', label: () => wp.i18n.__('Extras', 'calendarista-marina-lite'), component: Extras, icon: IconPackage },
  { key: 'compliance', label: () => wp.i18n.__('Tourist tax', 'calendarista-marina-lite'), component: TouristTax, icon: IconShieldCheck },
  { key: 'emails', label: () => wp.i18n.__('Emails', 'calendarista-marina-lite'), component: Emails, icon: IconMail },
  { key: 'settings', label: () => wp.i18n.__('Settings', 'calendarista-marina-lite'), component: Settings, icon: IconAdjustments },
  { key: 'help', label: () => wp.i18n.__('How do I…?', 'calendarista-marina-lite'), component: Help, icon: IconHelpCircle },
  { key: 'support', label: () => wp.i18n.__('Support', 'calendarista-marina-lite'), component: SupportLite, icon: IconLifebuoy },
  { key: 'upgrade', label: () => wp.i18n.__('Upgrade', 'calendarista-marina-lite'), component: Upgrade, icon: IconSparkles },
  { key: 'about', label: () => wp.i18n.__('About us', 'calendarista-marina-lite'), component: About, icon: IconInfoCircle },
];

/** WordPress's own admin mobile breakpoint. */
const MOBILE_QUERY = '(max-width: 782px)';

function screenFromHash(): string {
  // "#/help/extra-vehicle" is the help screen opened on one answer.
  const hash = window.location.hash.replace(/^#\/?/, '').split('/')[0];
  return SCREENS.some((s) => s.key === hash) ? hash : 'dashboard';
}

const STORAGE_KEY = 'calendaristaMarina.propertyId';

export default function App() {
  const [screen, setScreen] = useState(screenFromHash);
  const [propertyId, setPropertyIdState] = useState<number>(() => Number(window.localStorage.getItem(STORAGE_KEY) ?? 0));
  const [isMobile, setIsMobile] = useState(() => window.matchMedia(MOBILE_QUERY).matches);
  // The nav starts CLOSED on a phone (content first), open on desktop.
  const [navOpen, setNavOpen] = useState(() => !window.matchMedia(MOBILE_QUERY).matches);


  useEffect(() => {
    const onHash = () => setScreen(screenFromHash());
    window.addEventListener('hashchange', onHash);
    return () => window.removeEventListener('hashchange', onHash);
  }, []);

  useEffect(() => {
    const media = window.matchMedia(MOBILE_QUERY);
    const onChange = (event: MediaQueryListEvent) => {
      setIsMobile(event.matches);
      setNavOpen(!event.matches);
    };
    media.addEventListener('change', onChange);
    return () => media.removeEventListener('change', onChange);
  }, []);

  const { data: properties, loading: propertiesLoading, reload: reloadProperties } = useLoad(() => api.get<Property[]>('properties'));

  const list = useMemo(() => properties ?? [], [properties]);

  /*
   * A fresh install opens on the setup wizard instead of a dozen empty
   * screens — once, on load, and only when the owner has not navigated
   * somewhere specific (a deep link into Settings still lands there).
   */
  useEffect(() => {
    if (properties && properties.length === 0 && screenFromHash() === 'dashboard' && !/^#\/?[a-z]/.test(window.location.hash)) {
      window.location.hash = '#/setup';
      setScreen('setup');
    }
  }, [properties]);
  const effectiveId = useMemo(() => {
    if (list.some((p) => p.id === propertyId)) return propertyId;
    return list.length > 0 ? list[0].id : 0;
  }, [list, propertyId]);

  const context: PropertyContextValue = useMemo(
    () => ({
      properties: list,
      propertyId: effectiveId,
      property: list.find((p) => p.id === effectiveId) ?? null,
      setPropertyId: (id: number) => {
        setPropertyIdState(id);
        window.localStorage.setItem(STORAGE_KEY, String(id));
      },
      reloadProperties,
    }),
    [list, effectiveId, reloadProperties],
  );

  const ActiveScreen = SCREENS.find((s) => s.key === screen)?.component ?? Dashboard;

  return (
    <PropertyContext.Provider value={context}>
      {/*
        * Deliberately NOT Mantine's AppShell: it positions itself fixed to
        * the VIEWPORT, which puts it underneath the WP admin bar and admin
        * menu. A plain static flex layout stays inside #wpbody-content and
        * coexists with whatever chrome WordPress draws around it.
        */}
      <Paper withBorder radius="md" m="md" style={{ overflow: 'hidden' }}>
        <Group px="md" py="sm" justify="space-between" style={{ borderBottom: '1px solid var(--mantine-color-gray-3)' }}>
          <Group gap="sm">
            <Burger
              opened={navOpen}
              onClick={() => setNavOpen((open) => !open)}
              size="sm"
              aria-label={wp.i18n.__('Toggle navigation', 'calendarista-marina-lite')}
            />
            <ThemeIcon variant="filled" size="lg" radius="md">
              <IconAnchor size={20} stroke={1.8} />
            </ThemeIcon>
            <Title order={4}>{wp.i18n.__('Calendarista Marina Lite', 'calendarista-marina-lite')}</Title>
          </Group>
          <Group gap="sm">
            {/* One click from any screen: the question you cannot answer
                in ten seconds is the one you decide the plugin cannot do. */}
            <Button
              size="xs"
              variant="light"
              leftSection={<IconHelpCircle size={16} />}
              onClick={() => {
                window.location.hash = '#/help';
                setScreen('help');
              }}
            >
              {wp.i18n.__('How do I…?', 'calendarista-marina-lite')}
            </Button>
            {effectiveId > 0 && guestPreviewUrl(effectiveId) !== '' && (
              <Button
                size="xs"
                variant="default"
                leftSection={<IconEye size={16} />}
                component="a"
                href={guestPreviewUrl(effectiveId)}
                target="_blank"
                rel="noopener"
              >
                {wp.i18n.__('Preview as a guest', 'calendarista-marina-lite')}
              </Button>
            )}
            {list.length > 1 && (
              <Select
                size="xs"
                w={220}
                value={String(effectiveId)}
                onChange={(value) => value && context.setPropertyId(Number(value))}
                data={list.map((p) => ({ value: String(p.id), label: p.name }))}
                allowDeselect={false}
                aria-label={wp.i18n.__('Marina', 'calendarista-marina-lite')}
              />
            )}
            <Text size="xs" c="dimmed">
              v{bootConfig().version}
            </Text>
          </Group>
        </Group>
        <Flex align="stretch" style={{ position: 'relative' }}>
          {navOpen && (
            <Box
              w={210}
              p="xs"
              component="nav"
              style={
                isMobile
                  ? {
                      // Overlay on a phone so the content keeps its full width.
                      position: 'absolute',
                      top: 0,
                      bottom: 0,
                      left: 0,
                      zIndex: 5,
                      background: 'var(--mantine-color-body)',
                      borderRight: '1px solid var(--mantine-color-gray-3)',
                      boxShadow: 'var(--mantine-shadow-md)',
                      overflowY: 'auto',
                    }
                  : { borderRight: '1px solid var(--mantine-color-gray-3)', flexShrink: 0 }
              }
            >
              {SCREENS.map((s) => (
                <NavLink
                  key={s.key}
                  label={s.label()}
                  leftSection={<s.icon size={18} stroke={1.6} />}
                  active={screen === s.key}
                  variant="light"
                  style={{ borderRadius: 'var(--mantine-radius-md)' }}
                  onClick={() => {
                    window.location.hash = `#/${s.key}`;
                    setScreen(s.key);
                    if (isMobile) setNavOpen(false);
                  }}
                />
              ))}
            </Box>
          )}
          <Box p="md" style={{ flex: 1, minWidth: 0, minHeight: 480 }}>
            {/* key: a fresh intro per screen, so its hidden state is per screen. */}
            <ScreenIntro key={screen} screen={screen} />
            {/* Until the marina list has loaded, a marina-scoped screen would
                flash "you have not set up a marina yet" at an owner who has. */}
            {propertiesLoading && !properties ? <Loader /> : <ActiveScreen />}
          </Box>
        </Flex>
      </Paper>
    </PropertyContext.Provider>
  );
}
