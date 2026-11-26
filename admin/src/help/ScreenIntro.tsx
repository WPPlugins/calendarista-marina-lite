import { useState } from 'react';
import { Anchor, Button, CloseButton, Group, Paper, Text } from '@mantine/core';
import { IconBulb } from '@tabler/icons-react';
import { __ } from '@wordpress/i18n';
import { recipes } from './recipes';

/**
 * What each screen is for, in a sentence or two. Written for someone who
 * has never seen the plugin: the operator who does not know what a
 * "rate plan" is will not look it up — they will decide the plugin cannot
 * price their high season.
 */
function intros(): Record<string, string> {
  const text: Record<string, string> = {
    dashboard: wp.i18n.__('Today at a glance: who arrives and leaves, how full the marina is, and what you have taken.', 'calendarista-marina-lite'),
    reservations: wp.i18n.__('Every booking — from your website or entered here. Check guests in and out, change dates or berths, take payments and refunds.', 'calendarista-marina-lite'),
    properties: wp.i18n.__('Each marina has its own currency, timezone, tax, length unit and name for a berth. They apply to everything booked there.', 'calendarista-marina-lite'),
    'berth-types': wp.i18n.__('Types group berths that are priced and described the same way (Berth up to 12 m, Mooring buoy…). Photos, how many guests fit and how guests book live on the type.', 'calendarista-marina-lite'),
    berths: wp.i18n.__('Each bookable spot, with its code, type and what it offers. Boat size limits, amps and services drive the guests’ filters and the “won’t fit” warning.', 'calendarista-marina-lite'),
    'marina-map': wp.i18n.__('Upload your marina plan and place each berth on it. What you see here is exactly what guests see.', 'calendarista-marina-lite'),
    rates: wp.i18n.__('Prices per berth type. A rate plan holds rules (dates, nightly price, minimum stay, arrival days) and long-stay discounts.', 'calendarista-marina-lite'),
    channels: wp.i18n.__('Keep Airbnb, Booking.com and other sites in step through calendar links, so a night sold on one is closed on the others.', 'calendarista-marina-lite'),
    closures: wp.i18n.__('Take days off sale for the whole marina or for some berths: maintenance, dredging, a private event.', 'calendarista-marina-lite'),
    extras: wp.i18n.__('What guests can add at checkout — shore power, parking, pump-out, rentals — how each is priced, how many you have and which berths it applies to.', 'calendarista-marina-lite'),
    compliance: wp.i18n.__('The tourist tax your town charges per guest and night, and a monthly report to file it.', 'calendarista-marina-lite'),
    emails: wp.i18n.__('The emails guests and you receive. Change the wording; leave a field empty to keep the built-in text.', 'calendarista-marina-lite'),
    settings: wp.i18n.__('Staff access, your brand colour, how the booking map looks and what the checkout form asks guests.', 'calendarista-marina-lite'),
  };
  return text;
}

const STORAGE_KEY = 'calendaristaMarina.hiddenIntros';

function hiddenSet(): Set<string> {
  try {
    return new Set(JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? '[]') as string[]);
  } catch {
    return new Set();
  }
}

function saveHidden(set: Set<string>): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify([...set]));
  } catch {
    /* storage blocked: the intro simply comes back next time */
  }
}

/**
 * The strip above a screen: what it is for, plus the "How do I…?" answers
 * that lead here — taken from each recipe's own target screen, so the two
 * can never drift apart. Dismissible per screen (a per-browser convenience;
 * "Show tips" brings it back).
 */
export default function ScreenIntro({ screen }: { screen: string }) {
  const text = intros()[screen];
  const [hidden, setHidden] = useState(() => hiddenSet().has(screen));
  if (!text) return null;

  const toggle = (hide: boolean) => {
    const set = hiddenSet();
    if (hide) set.add(screen);
    else set.delete(screen);
    saveHidden(set);
    setHidden(hide);
  };

  if (hidden) {
    return (
      <Group justify="flex-end" mb={4}>
        <Anchor size="xs" c="dimmed" component="button" type="button" onClick={() => toggle(false)}>
          {wp.i18n.__('Show tips', 'calendarista-marina-lite')}
        </Anchor>
      </Group>
    );
  }

  const questions = recipes()
    .filter((recipe) => recipe.screen === screen)
    .slice(0, 4);

  return (
    <Paper withBorder radius="md" p="sm" mb="md" bg="var(--mantine-color-green-0)" style={{ borderColor: 'var(--mantine-color-green-2)' }}>
      <Group justify="space-between" align="flex-start" wrap="nowrap" gap="sm">
        <Group align="flex-start" wrap="nowrap" gap="sm">
          <IconBulb size={20} stroke={1.6} color="var(--mantine-color-green-7)" style={{ flexShrink: 0, marginTop: 2 }} />
          <div>
            <Text size="sm">{text}</Text>
            {questions.length > 0 && (
              <Group gap={6} mt={8}>
                <Text size="xs" c="dimmed">
                  {wp.i18n.__('Common questions:', 'calendarista-marina-lite')}
                </Text>
                {questions.map((recipe) => (
                  <Button
                    key={recipe.id}
                    size="compact-xs"
                    variant="white"
                    color="green"
                    onClick={() => {
                      window.location.hash = `#/help/${recipe.id}`;
                    }}
                  >
                    {recipe.title}
                  </Button>
                ))}
              </Group>
            )}
          </div>
        </Group>
        <CloseButton size="sm" aria-label={wp.i18n.__('Hide tips for this screen', 'calendarista-marina-lite')} onClick={() => toggle(true)} />
      </Group>
    </Paper>
  );
}
