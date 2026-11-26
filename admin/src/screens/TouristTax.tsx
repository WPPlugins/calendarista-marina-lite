import { Loader, Stack, Title } from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { api, qs } from '../api';
import { ErrorAlert, useLoad, NoPropertyYet } from '../ui';
import { useProperties } from '../App';
import TouristTaxPanel, { type TouristTaxConfig } from './TouristTaxPanel';

/** Lite only: the tourist tax rules and monthly report, on a screen of their own. */
export default function TouristTax() {
  const { propertyId, property } = useProperties();
  const { data: config, error, loading, reload } = useLoad(
    () => api.get<{ touristTax: TouristTaxConfig }>(`compliance/config${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }
  if (loading && !config) return <Loader />;

  return (
    <Stack maw={860}>
      <Title order={3}>{wp.i18n.__('Tourist tax', 'calendarista-marina-lite')}</Title>
      <ErrorAlert message={error} />
      {config && <TouristTaxPanel propertyId={propertyId} currency={property?.currency ?? 'EUR'} saved={config.touristTax} onSaved={reload} />}
    </Stack>
  );
}
