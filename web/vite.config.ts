import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

// In Docker the API is http://api:8000; run outside Docker, it is on localhost.
const apiUrl = process.env.API_URL ?? 'http://localhost:8000';

export default defineConfig({
  plugins: [react()],
  server: {
    host: true,
    port: 5173,
    strictPort: true,
    // The page calls /api/...; Vite passes it on to the API, so the browser sees one address (no CORS).
    proxy: {
      '/api': {
        target: apiUrl,
        rewrite: (path) => path.replace(/^\/api/, ''),
      },
    },
  },
});
