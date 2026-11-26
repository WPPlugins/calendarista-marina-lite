import { Anchor, Button, Card, Group, Stack, Text, Title } from '@mantine/core';
import { IconExternalLink } from '@tabler/icons-react';
import { __ } from '@wordpress/i18n';
import { bootConfig } from '../api';
import { upgradeUrl } from './Upgrade';

const FORUM_URL = 'https://wordpress.org/support/plugin/calendarista-marina-lite/';
const DOCS_URL = 'https://www.calendarista.com/calendarista-marina/marina-docs/';

/**
 * Lite only. Help for the free edition lives in the public WordPress.org
 * forum, where an answer helps the next person with the same question too.
 * The versions below are what a first reply asks for, so the screen shows
 * them for pasting into the post.
 */
export default function SupportLite() {
  const boot = bootConfig();
  return (
    <Stack maw={720}>
      <Card withBorder padding="xl">
        <Title order={3} ta="center" mb="sm">{wp.i18n.__('Get help', 'calendarista-marina-lite')}</Title>
        <Text size="sm" c="dimmed" ta="center" lh={1.7}>
          {wp.i18n.__('Most answers are already under “How do I…?” or in the documentation. If yours is not, ask in the support forum and we will reply there.', 'calendarista-marina-lite')}
        </Text>
      </Card>
      <Card withBorder padding="md">
        <Text fw={600} mb={6}>{wp.i18n.__('Start here', 'calendarista-marina-lite')}</Text>
        <Group gap="xl">
          <Anchor href="#/help" size="sm">{wp.i18n.__('How do I…?', 'calendarista-marina-lite')}</Anchor>
          <Anchor href={DOCS_URL} target="_blank" rel="noopener noreferrer" size="sm">{wp.i18n.__('Read the documentation', 'calendarista-marina-lite')}</Anchor>
        </Group>
      </Card>
      <Card withBorder padding="md">
        <Text fw={600} mb={6}>{wp.i18n.__('Ask in the forum', 'calendarista-marina-lite')}</Text>
        <Text size="sm" c="dimmed" lh={1.7} mb="sm">
          {wp.i18n.__('Describe what you expected and what happened instead, and include the versions below. Never post passwords or guest details in the forum.', 'calendarista-marina-lite')}
        </Text>
        <Text size="sm" ff="monospace" mb="sm">
          {`Calendarista Marina Lite ${boot.version} · WordPress ${boot.wpVersion} · PHP ${boot.phpVersion}`}
        </Text>
        <Group>
          <Button component="a" href={FORUM_URL} target="_blank" rel="noopener" rightSection={<IconExternalLink size={14} />}>
            {wp.i18n.__('Open the support forum', 'calendarista-marina-lite')}
          </Button>
        </Group>
      </Card>
      <Text size="sm" c="dimmed">
        {wp.i18n.__('Need a private answer by email?', 'calendarista-marina-lite')}{' '}
        <Anchor href={upgradeUrl('support')} target="_blank" rel="noopener" size="sm">{wp.i18n.__('Calendarista Marina includes direct email support.', 'calendarista-marina-lite')}</Anchor>
      </Text>
    </Stack>
  );
}
