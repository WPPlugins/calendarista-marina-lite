import { Anchor, Box, Card, Divider, Group, Stack, Text } from '@mantine/core';
import { IconWorld } from '@tabler/icons-react';
import { __ } from '@wordpress/i18n';
import { bootConfig } from '../api';
import typpsLogo from '../assets/typps-ai-solutions.png';

const WEBSITE_URL = 'https://www.typps.com';

/**
 * About us — Solo's AboutScreen ported to Mantine: hero card with the Typps
 * mark, "Made by Typps", Contact, then "This install".
 *
 * "This install" reports the versions that actually matter when a customer
 * reads them back to support: plugin, WordPress, PHP.
 */
export default function About() {
  const cfg = bootConfig();

  const rows: Array<{ label: string; value: string }> = [
    { label: wp.i18n.__('Version', 'calendarista-marina-lite'), value: cfg.version || '—' },
    { label: wp.i18n.__('WordPress', 'calendarista-marina-lite'), value: cfg.wpVersion || '—' },
    { label: wp.i18n.__('PHP', 'calendarista-marina-lite'), value: cfg.phpVersion || '—' },
  ];

  return (
    // The app is one full-bleed scrolling column; here the same column is
    // held to a readable measure rather than stretching across the canvas.
    <Stack maw={720}>
      <Card withBorder padding="xl" style={{ backgroundColor: '#ffffff' }}>
        <Group justify="center">
          <img
            src={typpsLogo}
            alt="Typps — Agentic AI Solutions"
            style={{ width: '100%', maxWidth: 260, height: 180, objectFit: 'contain' }}
          />
        </Group>
      </Card>

      <Card withBorder padding="md">
        <Text fw={600} mb={6}>
          {wp.i18n.__('Made by Typps', 'calendarista-marina-lite')}
        </Text>
        <Text size="sm" c="dimmed" lh={1.7}>
          {/* Single line on purpose: the i18n extractor's tsx pass reads one-line wp.i18n.__() calls only. */}
          {wp.i18n.__('Typps builds agentic AI systems that turn complex data into simple, powerful tools. Calendarista is one of our in-house products - a modern booking system that demonstrates how professionals can work smarter.', 'calendarista-marina-lite')}
        </Text>
      </Card>

      <Card withBorder padding="md">
        <Text fw={600} mb={6}>
          {wp.i18n.__('Contact', 'calendarista-marina-lite')}
        </Text>
        <Divider />
        <Group gap="sm" mih={44} py={8}>
          <IconWorld size={18} stroke={1.6} color="var(--mantine-color-green-7)" />
          <Text size="sm">{wp.i18n.__('Website', 'calendarista-marina-lite')}</Text>
          <Box style={{ flexGrow: 1 }} />
          <Anchor href={WEBSITE_URL} target="_blank" rel="noopener noreferrer" size="sm">
            {WEBSITE_URL}
          </Anchor>
        </Group>
      </Card>

      <Card withBorder padding="md">
        <Text fw={600} mb={6}>
          {wp.i18n.__('This install', 'calendarista-marina-lite')}
        </Text>
        {rows.map((row) => (
          <Box key={row.label}>
            <Divider />
            <Group gap="sm" mih={44} py={8}>
              <Text size="sm">{row.label}</Text>
              <Box style={{ flexGrow: 1 }} />
              <Text size="sm" c="dimmed">
                {row.value}
              </Text>
            </Group>
          </Box>
        ))}
      </Card>
    </Stack>
  );
}
