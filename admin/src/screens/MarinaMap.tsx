import { useEffect, useMemo, useRef, useState } from 'react';
import {
  Alert,
  Badge,
  Box,
  Button,
  Card,
  Code,
  CopyButton,
  Divider,
  Flex,
  Group,
  Loader,
  NumberInput,
  Stack,
  Switch,
  Text,
  TextInput,
  Title,
} from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { api, bootConfig, qs } from '../api';
import { ErrorAlert, messageOf, useLoad, NoPropertyYet } from '../ui';
import { useProperties } from '../App';

/**
 * The marina-map editor: plan mode by default — the operator uploads the marina
 * plan they already own and draws berths over it as rotated rectangles in
 * normalised canvas units. The exact geometry model the guest map renders,
 * so what you place here is what guests see.
 */

interface Shape {
  x: number;
  y: number;
  w: number;
  h: number;
  rot: number;
}

interface MapBerth {
  id: number;
  code: string;
  typeName: string;
  status: string;
  shape: Shape | null;
}

interface MapPayload {
  property: { id: number; name: string };
  config: { width: number; height: number; background: string | null };
  berths: MapBerth[];
}

function openMediaPicker(onPick: (url: string) => void): boolean {
  // wp.media ships untyped; the picker is optional plumbing, never required.
  const wpAny = (window as unknown as { wp?: { media?: unknown } }).wp;
  const media = wpAny?.media as
    | undefined
    | ((options: object) => {
        open: () => void;
        on: (event: string, handler: () => void) => void;
        state: () => { get: (key: string) => { first: () => { toJSON: () => { url?: string } } } };
      });
  if (typeof media !== 'function') return false;
  const frame = media({
    title: wp.i18n.__('Choose the marina plan image', 'calendarista-marina-lite'),
    multiple: false,
    library: { type: 'image' },
  });
  frame.on('select', () => {
    const url = frame.state().get('selection').first().toJSON().url;
    if (url) onPick(url);
  });
  frame.open();
  return true;
}

export default function MarinaMap() {
  const { propertyId } = useProperties();
  const { data, error: loadError, loading } = useLoad(
    () => api.get<MapPayload>(`marina-map${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );

  const [shapes, setShapes] = useState<Record<number, Shape | null>>({});
  const [config, setConfig] = useState({ width: 1000, height: 700, background: '' });
  const [allowSvg, setAllowSvg] = useState<boolean | null>(null);
  const [svgSaving, setSvgSaving] = useState(false);
  const [selectedId, setSelectedId] = useState(0);
  const [dirty, setDirty] = useState(false);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  const svgRef = useRef<SVGSVGElement | null>(null);
  const dragRef = useRef<{ id: number; dx: number; dy: number } | null>(null);

  useEffect(() => {
    if (!data) return;
    const initial: Record<number, Shape | null> = {};
    for (const berth of data.berths) initial[berth.id] = berth.shape;
    setShapes(initial);
    setConfig({
      width: data.config.width,
      height: data.config.height,
      background: data.config.background ?? '',
    });
    setSelectedId(0);
    setDirty(false);
  }, [data]);

  const isOwner = bootConfig().isMainAdmin;

  useEffect(() => {
    if (!isOwner || allowSvg !== null) return;
    api
      .get<{ general: { allowSvgUploads?: boolean } }>('settings')
      .then((s) => setAllowSvg(!!s.general.allowSvgUploads))
      .catch(() => setAllowSvg(false));
  }, [isOwner, allowSvg]);

  const toggleSvg = async (next: boolean) => {
    setSvgSaving(true);
    setError('');
    try {
      await api.put('settings', { general: { allowSvgUploads: next } });
      setAllowSvg(next);
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSvgSaving(false);
    }
  };

  const berths = data?.berths ?? [];
  const placed = useMemo(() => berths.filter((p) => shapes[p.id]), [berths, shapes]);
  const unplaced = useMemo(() => berths.filter((p) => !shapes[p.id]), [berths, shapes]);
  const selected = berths.find((p) => p.id === selectedId) ?? null;
  const selectedShape = selected ? shapes[selected.id] ?? null : null;

  const toCanvas = (clientX: number, clientY: number) => {
    const rect = svgRef.current?.getBoundingClientRect();
    if (!rect || rect.width === 0) return { x: 0, y: 0 };
    return {
      x: ((clientX - rect.left) / rect.width) * config.width,
      y: ((clientY - rect.top) / rect.height) * config.height,
    };
  };

  const updateShape = (id: number, patch: Partial<Shape>) => {
    setShapes((prev) => {
      const current = prev[id];
      if (!current) return prev;
      return { ...prev, [id]: { ...current, ...patch } };
    });
    setDirty(true);
  };

  const place = (berth: MapBerth) => {
    setShapes((prev) => ({
      ...prev,
      [berth.id]: { x: Math.round(config.width / 2), y: Math.round(config.height / 2), w: 50, h: 34, rot: 0 },
    }));
    setSelectedId(berth.id);
    setDirty(true);
  };

  const unplace = (id: number) => {
    setShapes((prev) => ({ ...prev, [id]: null }));
    if (selectedId === id) setSelectedId(0);
    setDirty(true);
  };

  const onPointerMove = (e: React.PointerEvent) => {
    const drag = dragRef.current;
    if (!drag) return;
    const pt = toCanvas(e.clientX, e.clientY);
    updateShape(drag.id, {
      x: Math.round(Math.max(0, Math.min(config.width, pt.x - drag.dx)) * 10) / 10,
      y: Math.round(Math.max(0, Math.min(config.height, pt.y - drag.dy)) * 10) / 10,
    });
  };

  const save = async () => {
    setSaving(true);
    setError('');
    setSaved(false);
    try {
      await api.put('marina-map/config', {
        property_id: propertyId,
        width: config.width,
        height: config.height,
        background: config.background.trim() === '' ? null : config.background.trim(),
      });
      await api.put('marina-map/shapes', { property_id: propertyId, shapes });
      setDirty(false);
      setSaved(true);
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }
  if (loading && !data) return <Loader />;

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Marina map', 'calendarista-marina-lite')}</Title>
        <Group gap="sm">
          {saved && !dirty && (
            <Text size="sm" c="green">
              {wp.i18n.__('Saved.', 'calendarista-marina-lite')}
            </Text>
          )}
          <Button onClick={save} loading={saving} disabled={!dirty}>
            {wp.i18n.__('Save map', 'calendarista-marina-lite')}
          </Button>
        </Group>
      </Group>
      <ErrorAlert message={error || loadError} />

      <Flex gap="md" align="flex-start" wrap="wrap">
        {/* Canvas */}
        <Box style={{ flex: '1 1 480px', minWidth: 320 }}>
          <svg
            ref={svgRef}
            viewBox={`0 0 ${config.width} ${config.height}`}
            style={{
              width: '100%',
              height: 'auto',
              aspectRatio: `${config.width} / ${config.height}`,
              display: 'block',
              background: 'var(--mantine-color-gray-1)',
              border: '1px solid var(--mantine-color-gray-3)',
              borderRadius: 8,
              touchAction: 'none',
            }}
            onPointerMove={onPointerMove}
            onPointerUp={() => {
              dragRef.current = null;
            }}
            onPointerLeave={() => {
              dragRef.current = null;
            }}
          >
            {config.background !== '' && (
              <image href={config.background} x={0} y={0} width={config.width} height={config.height} preserveAspectRatio="xMidYMid slice" />
            )}
            {placed.map((berth) => {
              const s = shapes[berth.id];
              if (!s) return null;
              const isSel = berth.id === selectedId;
              return (
                <g
                  key={berth.id}
                  transform={`rotate(${s.rot} ${s.x} ${s.y})`}
                  style={{ cursor: 'grab' }}
                  onPointerDown={(e) => {
                    e.preventDefault();
                    setSelectedId(berth.id);
                    const pt = toCanvas(e.clientX, e.clientY);
                    dragRef.current = { id: berth.id, dx: pt.x - s.x, dy: pt.y - s.y };
                  }}
                >
                  <rect
                    x={s.x - s.w / 2}
                    y={s.y - s.h / 2}
                    width={s.w}
                    height={s.h}
                    rx={3}
                    fill={isSel ? 'var(--mantine-color-green-6)' : 'var(--mantine-color-green-3)'}
                    fillOpacity={0.85}
                    stroke={isSel ? 'var(--mantine-color-dark-6)' : 'var(--mantine-color-green-8)'}
                    strokeWidth={isSel ? 2.5 : 1}
                  />
                  <text
                    x={s.x}
                    y={s.y + 4}
                    textAnchor="middle"
                    fontSize={11}
                    fontFamily="ui-monospace, monospace"
                    fill={isSel ? '#fff' : 'var(--mantine-color-dark-7)'}
                    pointerEvents="none"
                  >
                    {berth.code}
                  </text>
                </g>
              );
            })}
          </svg>
          <Text size="xs" c="dimmed" mt={4}>
            {wp.i18n.__('Drag a shape to move it. Click to select, then adjust size and rotation on the right.', 'calendarista-marina-lite')}
          </Text>
        </Box>

        {/* Side controls */}
        <Stack style={{ flex: '0 0 280px' }} gap="sm">
          <Card withBorder padding="sm">
            <Text fw={600} size="sm" mb="xs">
              {wp.i18n.__('Canvas', 'calendarista-marina-lite')}
            </Text>
            <Group grow>
              <NumberInput
                size="xs"
                label={wp.i18n.__('Width', 'calendarista-marina-lite')}
                value={config.width}
                min={200}
                max={4000}
                onChange={(value) => {
                  setConfig({ ...config, width: Number(value) || 1000 });
                  setDirty(true);
                }}
              />
              <NumberInput
                size="xs"
                label={wp.i18n.__('Height', 'calendarista-marina-lite')}
                value={config.height}
                min={200}
                max={4000}
                onChange={(value) => {
                  setConfig({ ...config, height: Number(value) || 700 });
                  setDirty(true);
                }}
              />
            </Group>
            <TextInput
              size="xs"
              mt="xs"
              label={wp.i18n.__('Background plan image', 'calendarista-marina-lite')}
              description={wp.i18n.__('JPG, PNG or WebP all work — use one for an aerial photo or a scanned plan. An SVG stays sharp however far guests zoom in, so it is the best choice for a drawn plan (WordPress does not accept SVG uploads unless you enable this below).', 'calendarista-marina-lite')}
              placeholder="https://…"
              value={config.background}
              onChange={(e) => {
                setConfig({ ...config, background: e.currentTarget.value });
                setDirty(true);
              }}
            />
            <Group mt="xs" gap="xs">
              <Button
                size="compact-xs"
                variant="light"
                onClick={() => {
                  const opened = openMediaPicker((url) => {
                    setConfig((c) => ({ ...c, background: url }));
                    setDirty(true);
                  });
                  if (!opened) setError(wp.i18n.__('The media library is not available here — paste an image URL instead.', 'calendarista-marina-lite'));
                }}
              >
                {wp.i18n.__('Choose image', 'calendarista-marina-lite')}
              </Button>
              {config.background !== '' && (
                <Button
                  size="compact-xs"
                  variant="subtle"
                  color="red"
                  onClick={() => {
                    setConfig({ ...config, background: '' });
                    setDirty(true);
                  }}
                >
                  {wp.i18n.__('Clear', 'calendarista-marina-lite')}
                </Button>
              )}
            </Group>
            <Text size="xs" c="dimmed" mt="xs">
              {wp.i18n.__('The image is scaled to cover the canvas above, so anything outside those proportions is cropped — set the width and height to match your image.', 'calendarista-marina-lite')}
            </Text>
            {isOwner && (
              <Switch
                mt="sm"
                size="xs"
                checked={allowSvg === true}
                disabled={allowSvg === null || svgSaving}
                onChange={(e) => void toggleSvg(e.currentTarget.checked)}
                label={wp.i18n.__('Allow SVG plans to be uploaded', 'calendarista-marina-lite')}
                description={wp.i18n.__('WordPress blocks SVG because it can carry scripts. With this on, only you — the site owner — can upload one, and every SVG is stripped of scripts and external references before it is stored.', 'calendarista-marina-lite')}
              />
            )}
          </Card>

          {selected && selectedShape && (
            <Card withBorder padding="sm">
              <Group justify="space-between" mb="xs">
                <Text fw={600} size="sm">
                  {selected.code} — {selected.typeName}
                </Text>
                <Button size="compact-xs" variant="subtle" color="red" onClick={() => unplace(selected.id)}>
                  {wp.i18n.__('Remove', 'calendarista-marina-lite')}
                </Button>
              </Group>
              <Group grow>
                <NumberInput
                  size="xs"
                  label={wp.i18n.__('Width', 'calendarista-marina-lite')}
                  value={selectedShape.w}
                  min={4}
                  max={500}
                  onChange={(value) => updateShape(selected.id, { w: Number(value) || 50 })}
                />
                <NumberInput
                  size="xs"
                  label={wp.i18n.__('Height', 'calendarista-marina-lite')}
                  value={selectedShape.h}
                  min={4}
                  max={500}
                  onChange={(value) => updateShape(selected.id, { h: Number(value) || 34 })}
                />
              </Group>
              <NumberInput
                size="xs"
                mt="xs"
                label={wp.i18n.__('Rotation (degrees)', 'calendarista-marina-lite')}
                value={selectedShape.rot}
                min={-180}
                max={180}
                onChange={(value) => updateShape(selected.id, { rot: Number(value) || 0 })}
              />
            </Card>
          )}

          <Card withBorder padding="sm">
            <Text fw={600} size="sm" mb="xs">
              {wp.i18n.__('Not on the map yet', 'calendarista-marina-lite')}
            </Text>
            {unplaced.length === 0 ? (
              <Text size="xs" c="dimmed">
                {berths.length === 0
                  ? wp.i18n.__('No berths to place — create some first.', 'calendarista-marina-lite')
                  : wp.i18n.__('Every berth is placed.', 'calendarista-marina-lite')}
              </Text>
            ) : (
              <Group gap={6}>
                {unplaced.map((berth) => (
                  <Button key={berth.id} size="compact-xs" variant="light" onClick={() => place(berth)}>
                    + {berth.code}
                  </Button>
                ))}
              </Group>
            )}
            <Divider my="xs" />
            <Group gap={6}>
              <Badge variant="light" color="green">
                {placed.length} {wp.i18n.__('placed', 'calendarista-marina-lite')}
              </Badge>
              <Badge variant="light" color="gray">
                {unplaced.length} {wp.i18n.__('unplaced', 'calendarista-marina-lite')}
              </Badge>
            </Group>
            {dirty && (
              <Alert color="yellow" mt="xs" p="xs">
                <Text size="xs">{wp.i18n.__('Unsaved changes.', 'calendarista-marina-lite')}</Text>
              </Alert>
            )}
          </Card>
        </Stack>
      </Flex>
      <Text size="xs" c="dimmed">
        {wp.i18n.__('Tip: the guest map renders exactly this geometry — sizes are in canvas units, not metres.', 'calendarista-marina-lite')}
      </Text>
      <Card withBorder padding="md" maw={640}>
        <Text fw={600} mb={4}>
          {wp.i18n.__('Show the map on your site', 'calendarista-marina-lite')}
        </Text>
        <Text size="xs" c="dimmed" mb="sm">
          {wp.i18n.__('In the WordPress editor, add the “Calendarista Marina Map” block to any post or page — or paste this shortcode anywhere shortcodes work (classic editor, widgets, page builders):', 'calendarista-marina-lite')}
        </Text>
        <Group gap="xs">
          <Code fz="sm" px="sm" py={6}>{`[calendarista_marina_map property="${propertyId}"]`}</Code>
          <CopyButton value={`[calendarista_marina_map property="${propertyId}"]`}>
            {({ copied, copy }) => (
              <Button size="compact-sm" variant={copied ? 'filled' : 'light'} color={copied ? 'green' : undefined} onClick={copy}>
                {copied ? wp.i18n.__('Copied', 'calendarista-marina-lite') : wp.i18n.__('Copy shortcode', 'calendarista-marina-lite')}
              </Button>
            )}
          </CopyButton>
        </Group>
        <Text size="xs" c="dimmed" mt="sm">
          {wp.i18n.__('Make it fit your site: the block’s sidebar has Layout and Style panels (list-only, start in list view, hide filters or vessel length, flat or card frame, square corners, light or dark, your own accent colour). With the shortcode, add the same options, for example:', 'calendarista-marina-lite')}
        </Text>
        <Code block fz="xs" mt={6}>{`[calendarista_marina_map property="${propertyId}" view="list" filters="no" vessel="no" frame="flat" corners="square" theme="light" accent="#8b2f2f"]`}</Code>
      </Card>
    </Stack>
  );
}
