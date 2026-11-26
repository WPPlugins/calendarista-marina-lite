import { Anchor, Button, Card, Group, List, SimpleGrid, Stack, Text, ThemeIcon, Title } from '@mantine/core';
import { IconArrowRight, IconBuildingBank, IconCalendarTime, IconCreditCard, IconDeviceMobile, IconLifebuoy, type Icon } from '@tabler/icons-react';
import { __ } from '@wordpress/i18n';

/**
 * Lite only. The one place the free edition talks about the paid one, and
 * it waits to be opened: no banners on other screens, no notices across
 * wp-admin. WordPress.org asks plugins not to nag, and an owner who is
 * taking bookings happily should be left to do exactly that.
 *
 * What it lists is what the Lite build does not contain, and nothing else.
 * Lite is complete for taking bookings, however many marinas; this screen
 * describes what a busier one adds.
 */

const PRODUCT_URL = 'https://www.calendarista.com/calendarista-marina/';

/** The upgrade link, tagged so the site can tell where a visit came from. */
export function upgradeUrl(content: string): string {
  return `${PRODUCT_URL}?utm_source=wp-plugin&utm_medium=lite&utm_campaign=upgrade&utm_content=${encodeURIComponent(content)}`;
}

/**
 * A single quiet line where a feature of the full plugin would otherwise be,
 * so an owner looking for it learns where it lives instead of assuming it is
 * missing.
 */
export function ProHint({ children, content }: { children: string; content: string }) {
  return (
    <Text size="sm" c="dimmed">
      {children}{' '}
      <Anchor href={upgradeUrl(content)} target="_blank" rel="noopener" size="sm">
        {wp.i18n.__('About Calendarista Marina', 'calendarista-marina-lite')}
      </Anchor>
    </Text>
  );
}

interface Feature {
  icon: Icon;
  title: () => string;
  body: () => string;
}

const FEATURES: Feature[] = [
  {
    icon: IconCreditCard,
    title: () => wp.i18n.__('Online payments and deposits', 'calendarista-marina-lite'),
    body: () => wp.i18n.__('Guests pay a deposit or the full stay when they book, by card through Stripe’s hosted page or with PayPal. Refunds go back through the same provider from the reservation.', 'calendarista-marina-lite'),
  },
  {
    icon: IconCalendarTime,
    title: () => wp.i18n.__('Long stays', 'calendarista-marina-lite'),
    body: () => wp.i18n.__('Seasonal and annual contracts billed monthly, with electricity, water and gas meters read per berth and charged on the next invoice.', 'calendarista-marina-lite'),
  },
  {
    icon: IconBuildingBank,
    title: () => wp.i18n.__('Electronic invoices for Italy', 'calendarista-marina-lite'),
    body: () => wp.i18n.__('FatturaPA XML invoices numbered per marina and year, ready to send through your accountant or intermediary.', 'calendarista-marina-lite'),
  },
  {
    icon: IconDeviceMobile,
    title: () => wp.i18n.__('The companion app', 'calendarista-marina-lite'),
    body: () => wp.i18n.__('Arrivals, approvals and push notifications for new bookings on your phone, paired to your site with a QR code.', 'calendarista-marina-lite'),
  },
  {
    icon: IconLifebuoy,
    title: () => wp.i18n.__('Email support from the people who wrote it', 'calendarista-marina-lite'),
    body: () => wp.i18n.__('Write to us directly and a person answers within one business day.', 'calendarista-marina-lite'),
  },
];

export default function Upgrade() {
  return (
    <Stack maw={880} gap="lg">
      <Card withBorder padding="xl">
        <Stack gap="sm">
          <Title order={3}>{wp.i18n.__('When you outgrow Lite', 'calendarista-marina-lite')}</Title>
          <Text c="dimmed" lh={1.7}>
            {wp.i18n.__('Lite takes unlimited bookings, for every marina you run, and that does not change. Calendarista Marina adds what a busier marina needs: money up front, long stays, the paperwork some countries require, and help when you need it.', 'calendarista-marina-lite')}
          </Text>
          <Group>
            <Button component="a" href={upgradeUrl('screen')} target="_blank" rel="noopener" rightSection={<IconArrowRight size={16} />}>
              {wp.i18n.__('See Calendarista Marina', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      </Card>
      <SimpleGrid cols={{ base: 1, md: 2 }} spacing="md">
        {FEATURES.map((f) => (
          <Card key={f.title()} withBorder padding="md">
            <Group gap="sm" align="flex-start" wrap="nowrap">
              <ThemeIcon variant="light" size="lg" radius="md">
                <f.icon size={20} stroke={1.6} />
              </ThemeIcon>
              <Stack gap={4}>
                <Text fw={600}>{f.title()}</Text>
                <Text size="sm" c="dimmed" lh={1.6}>{f.body()}</Text>
              </Stack>
            </Group>
          </Card>
        ))}
      </SimpleGrid>
      <Card withBorder padding="md">
        <Text fw={600} mb={6}>{wp.i18n.__('Moving up keeps everything', 'calendarista-marina-lite')}</Text>
        <List size="sm" c="dimmed" spacing={4}>
          <List.Item>{wp.i18n.__('Your marinas, berths, rates, bookings and settings stay exactly where they are: both editions read the same tables.', 'calendarista-marina-lite')}</List.Item>
          <List.Item>{wp.i18n.__('Install Calendarista Marina and activate it. Lite steps aside by itself, and you can delete it afterwards without losing anything.', 'calendarista-marina-lite')}</List.Item>
        </List>
      </Card>
    </Stack>
  );
}
