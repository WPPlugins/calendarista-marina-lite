import { Card, Grid, Group, Loader, RingProgress, Stack, Table, Text, ThemeIcon, Title } from '@mantine/core';
import { AreaChart, BarChart } from '@mantine/charts';
import {
  IconClockPause,
  IconLogin2,
  IconLogout2,
  IconMapPin,
  IconUsersGroup,
  type Icon,
} from '@tabler/icons-react';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { Dashboard as DashboardData, DashboardRow } from '../types';
import { ErrorAlert, StatusBadge, money, useLoad } from '../ui';
import { useBerthLabelPlural, useProperties } from '../App';
import SetupChecklist from '../help/SetupChecklist';

function StatCard({ label, value, icon: StatIcon, color }: { label: string; value: string | number; icon: Icon; color: string }) {
  return (
    <Card withBorder padding="md" h="100%">
      <Group gap="sm" wrap="nowrap">
        <ThemeIcon variant="light" color={color} size={42} radius="md">
          <StatIcon size={22} stroke={1.7} />
        </ThemeIcon>
        <div>
          <Text size="xs" c="dimmed" tt="uppercase" fw={600}>
            {label}
          </Text>
          <Text fz={26} fw={700} lh={1.2}>
            {value}
          </Text>
        </div>
      </Group>
    </Card>
  );
}

function Board({ title, rows }: { title: string; rows: DashboardRow[] }) {
  return (
    <Card withBorder padding="md" h="100%">
      <Title order={5} mb="sm">
        {title}
      </Title>
      {rows.length === 0 ? (
        <Text c="dimmed" size="sm">
          {wp.i18n.__('Nothing today.', 'calendarista-marina-lite')}
        </Text>
      ) : (
        <Table striped highlightOnHover>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>{wp.i18n.__('Ref', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Guest', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Where', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Party', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Status', 'calendarista-marina-lite')}</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {rows.map((row) => (
              <Table.Tr key={row.id}>
                <Table.Td>{row.ref}</Table.Td>
                <Table.Td>{row.guestName || '—'}</Table.Td>
                <Table.Td>{row.berthCodes || '—'}</Table.Td>
                <Table.Td>{row.party}</Table.Td>
                <Table.Td>
                  <StatusBadge status={row.status} />
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      )}
    </Card>
  );
}

export default function Dashboard() {
  const { propertyId, property } = useProperties();
  const berthsLabel = useBerthLabelPlural();
  const currency = property?.currency ?? 'EUR';
  const { data, error, loading } = useLoad(
    () => api.get<DashboardData>(`dashboard${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );

  if (loading && !data) return <Loader />;

  const capacity = data?.counts.berthsActive ?? 0;
  const occupancyPct = data && capacity > 0 ? Math.round((data.occupiedTonight / capacity) * 100) : 0;

  const occupancyData = (data?.occupancySeries ?? []).map((point) => ({
    date: point.date.slice(5),
    [wp.i18n.__('Occupied', 'calendarista-marina-lite')]: point.occupied,
  }));
  const revenueData = (data?.revenueSeries ?? []).map((point) => ({
    month: point.month,
    [wp.i18n.__('Revenue', 'calendarista-marina-lite')]: point.total,
  }));

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Today', 'calendarista-marina-lite')}</Title>
        <Text c="dimmed">{data?.today}</Text>
      </Group>
      {propertyId > 0 && <SetupChecklist key={propertyId} propertyId={propertyId} />}
      <ErrorAlert message={error} />
      {data && (
        <>
          <Grid>
            <Grid.Col span={{ base: 6, sm: 4, lg: 2.4 }}>
              <StatCard label={wp.i18n.__('Arrivals', 'calendarista-marina-lite')} value={data.counts.arrivals} icon={IconLogin2} color="green" />
            </Grid.Col>
            <Grid.Col span={{ base: 6, sm: 4, lg: 2.4 }}>
              <StatCard label={wp.i18n.__('Departures', 'calendarista-marina-lite')} value={data.counts.departures} icon={IconLogout2} color="orange" />
            </Grid.Col>
            <Grid.Col span={{ base: 6, sm: 4, lg: 2.4 }}>
              <StatCard label={wp.i18n.__('In house', 'calendarista-marina-lite')} value={data.counts.inHouse} icon={IconUsersGroup} color="blue" />
            </Grid.Col>
            <Grid.Col span={{ base: 6, sm: 4, lg: 2.4 }}>
              <StatCard
                label={berthsLabel}
                value={`${data.counts.berthsActive}/${data.counts.berthsTotal}`}
                icon={IconMapPin}
                color="teal"
              />
            </Grid.Col>
            <Grid.Col span={{ base: 6, sm: 4, lg: 2.4 }}>
              <StatCard label={wp.i18n.__('Live holds', 'calendarista-marina-lite')} value={data.counts.liveHolds} icon={IconClockPause} color="yellow" />
            </Grid.Col>
          </Grid>

          <Grid>
            <Grid.Col span={{ base: 12, sm: 4, lg: 3 }}>
              <Card withBorder padding="md" h="100%">
                <Text size="xs" c="dimmed" tt="uppercase" fw={600}>
                  {wp.i18n.__('Occupancy tonight', 'calendarista-marina-lite')}
                </Text>
                <Group justify="center" mt="xs">
                  <RingProgress
                    size={150}
                    thickness={14}
                    roundCaps
                    sections={[{ value: occupancyPct, color: occupancyPct >= 90 ? 'orange' : 'green' }]}
                    label={
                      <div style={{ textAlign: 'center' }}>
                        <Text fz={26} fw={700}>
                          {occupancyPct}%
                        </Text>
                        <Text size="xs" c="dimmed">
                          {sprintf(
                            /* translators: 1: occupied count, 2: capacity. */
                            wp.i18n.__('%1$d of %2$d', 'calendarista-marina-lite'),
                            data.occupiedTonight,
                            capacity,
                          )}
                        </Text>
                      </div>
                    }
                  />
                </Group>
              </Card>
            </Grid.Col>
            <Grid.Col span={{ base: 12, sm: 8, lg: 9 }}>
              <Card withBorder padding="md" h="100%">
                <Text size="xs" c="dimmed" tt="uppercase" fw={600} mb="sm">
                  {wp.i18n.__('Occupied per night — next 30 days', 'calendarista-marina-lite')}
                </Text>
                <AreaChart
                  h={190}
                  data={occupancyData}
                  dataKey="date"
                  series={[{ name: wp.i18n.__('Occupied', 'calendarista-marina-lite'), color: 'green.6' }]}
                  curveType="monotone"
                  withDots={false}
                  yAxisProps={{ domain: [0, Math.max(capacity, 1)], allowDecimals: false }}
                  referenceLines={capacity > 0 ? [{ y: capacity, color: 'gray.5', label: wp.i18n.__('Capacity', 'calendarista-marina-lite') }] : []}
                />
              </Card>
            </Grid.Col>
          </Grid>

          <Card withBorder padding="md">
            <Text size="xs" c="dimmed" tt="uppercase" fw={600} mb="sm">
              {sprintf(
                /* translators: %s: currency code. */
                wp.i18n.__('Booked revenue by arrival month (%s)', 'calendarista-marina-lite'),
                currency,
              )}
            </Text>
            <BarChart
              h={180}
              data={revenueData}
              dataKey="month"
              series={[{ name: wp.i18n.__('Revenue', 'calendarista-marina-lite'), color: 'teal.6' }]}
              valueFormatter={(value) => money(value, currency)}
              withLegend={false}
              barProps={{ radius: 6 }}
            />
          </Card>

          <Grid>
            <Grid.Col span={{ base: 12, lg: 6 }}>
              <Board title={wp.i18n.__('Arriving today', 'calendarista-marina-lite')} rows={data.arrivalsToday} />
            </Grid.Col>
            <Grid.Col span={{ base: 12, lg: 6 }}>
              <Board title={wp.i18n.__('Departing today', 'calendarista-marina-lite')} rows={data.departuresToday} />
            </Grid.Col>
          </Grid>
        </>
      )}
    </Stack>
  );
}
