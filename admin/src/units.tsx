import { NumberInput } from '@mantine/core';
import type { ReactNode } from 'react';
import { useProperties } from './App';

/*
 * Metres in storage, the marina's unit on screen: the admin twin of
 * includes/Support/Length.php. Feet are shown to ONE decimal so a typed
 * 40 ft, stored as 12.19 m, reads back as 40 and not 39.99.
 */

export type LengthUnit = 'm' | 'ft';

const METRES_PER_FOOT = 0.3048;

/** The unit the current marina works in. */
export function useLengthUnit(): LengthUnit {
  return useProperties().property?.lengthUnit === 'ft' ? 'ft' : 'm';
}

/** A stored length as the marina reads it. */
export function shownLength(metres: number, unit: LengthUnit): number {
  return unit === 'ft' ? Math.round((metres / METRES_PER_FOOT) * 10) / 10 : Math.round(metres * 100) / 100;
}

/** What the marina typed, as metres to store. */
export function toMetres(value: number, unit: LengthUnit): number {
  return Math.round((unit === 'ft' ? value * METRES_PER_FOOT : value) * 100) / 100;
}

/** "12.5 m" / "41 ft". */
export function formatLength(metres: number, unit: LengthUnit): string {
  return `${shownLength(metres, unit)} ${unit}`;
}

/**
 * A length field. `value` and `onChange` are metres ('' = not set); the
 * field shows and takes the marina's unit and names it in the label.
 */
export function LengthInput({
  label,
  description,
  value,
  onChange,
  size,
}: {
  label: string;
  description?: ReactNode;
  value: number | '';
  onChange: (metres: number | '') => void;
  size?: 'xs' | 'sm';
}) {
  const unit = useLengthUnit();
  return (
    <NumberInput
      size={size}
      label={`${label} (${unit})`}
      description={description}
      value={value === '' ? '' : shownLength(value, unit)}
      onChange={(next) => onChange(next === '' ? '' : toMetres(Number(next) || 0, unit))}
      min={0}
      decimalScale={unit === 'ft' ? 1 : 2}
    />
  );
}
