import { useEffect, useState } from 'react';
import {
  Accordion,
  Alert,
  Badge,
  Button,
  Card,
  Checkbox,
  Group,
  Loader,
  Stack,
  Text,
  Textarea,
  TextInput,
  Title,
} from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { api } from '../api';
import { ErrorAlert, messageOf, useLoad } from '../ui';

/**
 * Operator-editable email templates. The token legend comes from the SERVER
 * (the same registry the engine renders from), so this screen can never
 * advertise a token the mailer does not know.
 */

type TemplateType = 'guest_confirmation' | 'guest_cancellation' | 'operator_notification';

interface TemplateOverride {
  subject: string;
  body: string;
  enabled: boolean;
}

interface EmailsPayload {
  emails: {
    fromName: string;
    fromAddress: string;
    operatorAddress: string;
    templates: Partial<Record<TemplateType, TemplateOverride>>;
  };
  defaults: Record<TemplateType, { subject: string; body: string }>;
  tokens: Record<string, string>;
  adminEmail: string;
  canEdit: boolean;
}

const TYPE_LABEL: Record<TemplateType, () => string> = {
  guest_confirmation: () => wp.i18n.__('Guest confirmation', 'calendarista-marina-lite'),
  guest_cancellation: () => wp.i18n.__('Guest cancellation', 'calendarista-marina-lite'),
  operator_notification: () => wp.i18n.__('Operator notification', 'calendarista-marina-lite'),
};

const TYPES: TemplateType[] = ['guest_confirmation', 'guest_cancellation', 'operator_notification'];

/**
 * Live preview of the CURRENT draft, rendered server-side with sample data
 * through the same engine, fall-through and layout a real send uses.
 * Debounced while typing; the sandboxed iframe keeps the (operator-authored)
 * HTML inert inside wp-admin.
 */
function EmailPreview({ type, subject, body }: { type: TemplateType; subject: string; body: string }) {
  const [preview, setPreview] = useState<{ subject: string; html: string } | null>(null);
  const [failed, setFailed] = useState('');

  useEffect(() => {
    let stale = false;
    const handle = setTimeout(async () => {
      try {
        const result = await api.post<{ subject: string; html: string }>('settings/emails/preview', { type, subject, body });
        if (!stale) {
          setPreview(result);
          setFailed('');
        }
      } catch (e) {
        if (!stale) setFailed(messageOf(e));
      }
    }, 400);
    return () => {
      stale = true;
      clearTimeout(handle);
    };
  }, [type, subject, body]);

  return (
    <Stack gap={6}>
      <Text fw={600} size="sm">
        {wp.i18n.__('Live preview', 'calendarista-marina-lite')}
      </Text>
      {failed !== '' && (
        <Text size="xs" c="red">
          {failed}
        </Text>
      )}
      {preview && (
        <>
          <Text size="sm" lineClamp={1}>
            <Text span c="dimmed">
              {wp.i18n.__('Subject:', 'calendarista-marina-lite')}
            </Text>{' '}
            {preview.subject}
          </Text>
          <iframe
            title={wp.i18n.__('Email preview', 'calendarista-marina-lite')}
            sandbox=""
            srcDoc={preview.html}
            style={{ width: '100%', height: 440, border: '1px solid var(--mantine-color-default-border)', borderRadius: 8, background: '#f1f4f0' }}
          />
        </>
      )}
    </Stack>
  );
}

export default function Emails() {
  const { data, error: loadError, loading, reload } = useLoad(() => api.get<EmailsPayload>('settings/emails'));
  const [fromName, setFromName] = useState('');
  const [fromAddress, setFromAddress] = useState('');
  const [operatorAddress, setOperatorAddress] = useState('');
  const [templates, setTemplates] = useState<Partial<Record<TemplateType, TemplateOverride>>>({});
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  const [testing, setTesting] = useState<TemplateType | null>(null);
  const [tested, setTested] = useState('');
  const [openTemplate, setOpenTemplate] = useState<string | null>(null);

  useEffect(() => {
    if (!data) return;
    setFromName(data.emails.fromName);
    setFromAddress(data.emails.fromAddress);
    setOperatorAddress(data.emails.operatorAddress);
    setTemplates(data.emails.templates ?? {});
  }, [data]);

  const overrideOf = (type: TemplateType): TemplateOverride =>
    templates[type] ?? { subject: '', body: '', enabled: true };

  const patchTemplate = (type: TemplateType, patch: Partial<TemplateOverride>) => {
    setTemplates((prev) => ({ ...prev, [type]: { ...overrideOf(type), ...patch } }));
  };

  const save = async () => {
    setSaving(true);
    setError('');
    setSaved(false);
    try {
      await api.put('settings/emails', {
        emails: { fromName, fromAddress, operatorAddress, templates },
      });
      setSaved(true);
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  const sendTest = async (type: TemplateType) => {
    setTesting(type);
    setError('');
    setTested('');
    try {
      await api.post('settings/emails/test', { type, recipient: data?.adminEmail ?? '' });
      setTested(type);
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setTesting(null);
    }
  };

  if (loading && !data) return <Loader />;

  return (
    <Stack maw={760}>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Emails', 'calendarista-marina-lite')}</Title>
        <Button onClick={save} loading={saving} disabled={!data?.canEdit}>
          {wp.i18n.__('Save', 'calendarista-marina-lite')}
        </Button>
      </Group>
      <ErrorAlert message={error || loadError} />
      {saved && <Alert color="green">{wp.i18n.__('Saved.', 'calendarista-marina-lite')}</Alert>}
      {data && !data.canEdit && (
        <Alert color="yellow">{wp.i18n.__('Only the site owner can change email settings.', 'calendarista-marina-lite')}</Alert>
      )}

      <Card withBorder padding="md">
        <Text fw={600} mb="xs">
          {wp.i18n.__('Sender', 'calendarista-marina-lite')}
        </Text>
        <Group grow>
          <TextInput
            label={wp.i18n.__('From name', 'calendarista-marina-lite')}
            placeholder={wp.i18n.__('Site name', 'calendarista-marina-lite')}
            value={fromName}
            onChange={(e) => setFromName(e.currentTarget.value)}
            disabled={!data?.canEdit}
          />
          <TextInput
            label={wp.i18n.__('From address', 'calendarista-marina-lite')}
            placeholder={wp.i18n.__('WordPress default', 'calendarista-marina-lite')}
            value={fromAddress}
            onChange={(e) => setFromAddress(e.currentTarget.value)}
            disabled={!data?.canEdit}
          />
        </Group>
        <TextInput
          mt="xs"
          label={wp.i18n.__('Operator notifications go to', 'calendarista-marina-lite')}
          placeholder={data?.adminEmail ?? ''}
          value={operatorAddress}
          onChange={(e) => setOperatorAddress(e.currentTarget.value)}
          disabled={!data?.canEdit}
        />
        <Text size="xs" c="dimmed" mt="xs">
          {wp.i18n.__('Email colors follow the brand color in Settings.', 'calendarista-marina-lite')}
        </Text>
      </Card>

      <Accordion variant="separated" value={openTemplate} onChange={setOpenTemplate}>
        {TYPES.map((type) => {
          const override = overrideOf(type);
          const defaults = data?.defaults[type];
          return (
            <Accordion.Item key={type} value={type}>
              <Accordion.Control>
                <Group gap="sm">
                  <Text fw={600}>{TYPE_LABEL[type]()}</Text>
                  {!override.enabled && (
                    <Badge color="gray" variant="light">
                      {wp.i18n.__('Disabled', 'calendarista-marina-lite')}
                    </Badge>
                  )}
                  {(override.subject !== '' || override.body !== '') && (
                    <Badge color="green" variant="light">
                      {wp.i18n.__('Customised', 'calendarista-marina-lite')}
                    </Badge>
                  )}
                </Group>
              </Accordion.Control>
              <Accordion.Panel>
                <Stack gap="sm">
                  <Checkbox
                    label={wp.i18n.__('Send this email', 'calendarista-marina-lite')}
                    checked={override.enabled}
                    onChange={(e) => patchTemplate(type, { enabled: e.currentTarget.checked })}
                    disabled={!data?.canEdit}
                  />
                  <TextInput
                    label={wp.i18n.__('Subject', 'calendarista-marina-lite')}
                    description={wp.i18n.__('Leave empty to use the default', 'calendarista-marina-lite')}
                    placeholder={defaults?.subject ?? ''}
                    value={override.subject}
                    onChange={(e) => patchTemplate(type, { subject: e.currentTarget.value })}
                    disabled={!data?.canEdit}
                  />
                  <Textarea
                    label={wp.i18n.__('Body (HTML)', 'calendarista-marina-lite')}
                    description={wp.i18n.__('Leave empty to use the default', 'calendarista-marina-lite')}
                    placeholder={defaults?.body ?? ''}
                    value={override.body}
                    onChange={(e) => patchTemplate(type, { body: e.currentTarget.value })}
                    autosize
                    minRows={5}
                    maxRows={16}
                    styles={{ input: { fontFamily: 'ui-monospace, monospace', fontSize: 12.5 } }}
                    disabled={!data?.canEdit}
                  />
                  <Group>
                    <Button
                      size="compact-sm"
                      variant="light"
                      loading={testing === type}
                      disabled={!data?.canEdit}
                      onClick={() => void sendTest(type)}
                    >
                      {wp.i18n.__('Send a test to', 'calendarista-marina-lite')} {data?.adminEmail}
                    </Button>
                    {tested === type && (
                      <Text size="sm" c="green">
                        {wp.i18n.__('Sent.', 'calendarista-marina-lite')}
                      </Text>
                    )}
                  </Group>
                  {openTemplate === type && <EmailPreview type={type} subject={override.subject} body={override.body} />}
                </Stack>
              </Accordion.Panel>
            </Accordion.Item>
          );
        })}
      </Accordion>

      <Card withBorder padding="md">
        <Text fw={600} mb="xs">
          {wp.i18n.__('Available tokens', 'calendarista-marina-lite')}
        </Text>
        <Text size="xs" c="dimmed" mb="sm">
          {wp.i18n.__('Write {{token}} in a subject or body. Tokens marked with {{{…}}} insert formatted HTML.', 'calendarista-marina-lite')}
        </Text>
        <Stack gap={4}>
          {Object.entries(data?.tokens ?? {}).map(([token, description]) => (
            <Group key={token} gap="sm" wrap="nowrap">
              <Text size="xs" ff="monospace" w={170} style={{ flexShrink: 0 }}>
                {'{{' + token + '}}'}
              </Text>
              <Text size="xs" c="dimmed">
                {description}
              </Text>
            </Group>
          ))}
        </Stack>
      </Card>
    </Stack>
  );
}
