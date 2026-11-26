import { useEffect, useMemo, useState } from 'react';
import { Accordion, Anchor, Badge, Button, Group, List, Stack, Text, TextInput, Title } from '@mantine/core';
import { IconSearch } from '@tabler/icons-react';
import { __, sprintf } from '@wordpress/i18n';
import { recipes, search, type RecipeStatus } from '../help/recipes';

const STATUS: Record<RecipeStatus, { color: string; label: () => string }> = {
  yes: { color: 'green', label: () => wp.i18n.__('You can do this', 'calendarista-marina-lite') },
  workaround: { color: 'yellow', label: () => wp.i18n.__('Partly — read the note', 'calendarista-marina-lite') },
  no: { color: 'gray', label: () => wp.i18n.__('Not yet — workaround inside', 'calendarista-marina-lite') },
};

/**
 * "How do I…?" — searchable answers in the operator's own words. The
 * question an operator cannot answer in ten seconds is the one they decide
 * the plugin cannot do; this screen exists so that never happens silently.
 * A search with no match says so and points at Support, so the question
 * reaches us instead of turning into a refund.
 */
export default function Help() {
  const all = useMemo(() => recipes(), []);
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState<string | null>(null);

  // "#/help/<id>" (from a screen's Common questions) opens that answer.
  useEffect(() => {
    const fromHash = () => {
      const id = window.location.hash.replace(/^#\/?help\/?/, '');
      if (id && all.some((r) => r.id === id)) {
        setQuery('');
        setOpen(id);
        window.requestAnimationFrame(() => document.getElementById(`cmr-recipe-${id}`)?.scrollIntoView({ block: 'center' }));
      }
    };
    fromHash();
    window.addEventListener('hashchange', fromHash);
    return () => window.removeEventListener('hashchange', fromHash);
  }, [all]);
  const results = useMemo(() => search(all, query), [all, query]);

  return (
    <Stack maw={820}>
      <div>
        <Title order={3}>{wp.i18n.__('How do I…?', 'calendarista-marina-lite')}</Title>
        <Text size="sm" c="dimmed">
          {wp.i18n.__('Type what you want to do, in your own words — “shore power”, “per metre”, “high season”, “minimum stay”.', 'calendarista-marina-lite')}
        </Text>
      </div>
      <TextInput
        size="md"
        leftSection={<IconSearch size={18} />}
        placeholder={wp.i18n.__('How do I…', 'calendarista-marina-lite')}
        value={query}
        onChange={(e) => {
          setQuery(e.currentTarget.value);
          setOpen(null);
        }}
        aria-label={wp.i18n.__('Search the answers', 'calendarista-marina-lite')}
        data-autofocus
        autoFocus
      />
      {query.trim() !== '' && (
        <Text size="xs" c="dimmed">
          {sprintf(wp.i18n.__('%d answers', 'calendarista-marina-lite'), results.length)}
        </Text>
      )}

      {results.length === 0 ? (
        <Stack gap={6} p="md" style={{ border: '1px dashed var(--mantine-color-gray-4)', borderRadius: 8 }}>
          <Text fw={600}>{wp.i18n.__('No answer for that yet.', 'calendarista-marina-lite')}</Text>
          <Text size="sm" c="dimmed">
            {wp.i18n.__('Try another word — or ask us. If the plugin can do it we will tell you how; if it cannot yet, your request helps decide what we build next.', 'calendarista-marina-lite')}
          </Text>
          <Group>
            <Button size="xs" variant="light" onClick={() => (window.location.hash = '#/support')}>
              {wp.i18n.__('Ask us', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      ) : (
        <Accordion value={open} onChange={setOpen} variant="separated">
          {results.map((recipe) => (
            <Accordion.Item key={recipe.id} value={recipe.id} id={`cmr-recipe-${recipe.id}`}>
              <Accordion.Control>
                <Group justify="space-between" wrap="nowrap" gap="sm">
                  <Text fw={500}>{recipe.title}</Text>
                  <Badge color={STATUS[recipe.status].color} variant="light" style={{ flexShrink: 0 }}>
                    {STATUS[recipe.status].label()}
                  </Badge>
                </Group>
              </Accordion.Control>
              <Accordion.Panel>
                <Stack gap="sm">
                  <List type="ordered" spacing={4} size="sm">
                    {recipe.steps.map((step, index) => (
                      <List.Item key={index}>{step}</List.Item>
                    ))}
                  </List>
                  {recipe.note && (
                    <Text size="sm" c="dimmed">
                      {recipe.note}
                    </Text>
                  )}
                  {recipe.screen && (
                    <Group>
                      <Button size="xs" onClick={() => (window.location.hash = `#/${recipe.screen}`)}>
                        {recipe.screenLabel}
                      </Button>
                    </Group>
                  )}
                </Stack>
              </Accordion.Panel>
            </Accordion.Item>
          ))}
        </Accordion>
      )}

      <Text size="xs" c="dimmed">
        {wp.i18n.__('Still stuck?', 'calendarista-marina-lite')}{' '}
        <Anchor size="xs" href="#/support">
          {wp.i18n.__('Write to us', 'calendarista-marina-lite')}
        </Anchor>{' '}
        {wp.i18n.__('— tell us what you are trying to set up and we will walk you through it.', 'calendarista-marina-lite')}
      </Text>
    </Stack>
  );
}
