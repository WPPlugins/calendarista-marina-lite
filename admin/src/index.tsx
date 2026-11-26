import { createRoot } from 'react-dom/client';
import { MantineProvider, createTheme } from '@mantine/core';
import '@mantine/core/styles.css';
import '@mantine/charts/styles.css';
import './admin.css';
import { bootConfig } from './api';
import App from './App';

/**
 * Mount inside #wpbody-content. Mantine renders into its own subtree; the
 * theme's font stack inherits WP admin's so the SPA doesn't look pasted in.
 */
/* Marina navy (#173f5f at shade 8), lightest to darkest. */
const navy = ['#eef3f7', '#dce6ee', '#b8cddc', '#92b2ca', '#7199b9', '#5b89ae', '#4f81a9', '#3f6f95', '#173f5f', '#102f48'] as const;

const theme = createTheme({
  fontFamily:
    '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif',
  colors: { navy },
  primaryColor: 'navy',
  primaryShade: 8,
  defaultRadius: 'md',
});

const container = document.getElementById(bootConfig().rootId);
if (container) {
  container.classList.add('cmr-admin');
  createRoot(container).render(
    <MantineProvider theme={theme}>
      <App />
    </MantineProvider>,
  );
}
