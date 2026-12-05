import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import fs from 'fs';
import path from 'path';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => {
  // Only VITE_* values are loaded. In development the SPA calls /api/v1 and
  // Vite proxies it to the Laravel server from VITE_DEV_API_TARGET, keeping
  // loopback addresses out of client source and production bundles.
  const env = loadEnv(mode, process.cwd(), 'VITE_');
  // No frontend .env is required. The dev proxy falls back to the local
  // Laravel server; the production bundle never uses this value.
  const apiTarget = env.VITE_DEV_API_TARGET?.trim() || 'http://127.0.0.1:8000';

  // Build straight into Laravel's public directory so a single web root
  // serves both the SPA and the API. `emptyOutDir` stays false because that
  // directory also holds index.php, .htaccess, etc.
  const outDir = path.resolve(import.meta.dirname, '../public');

  return {
    plugins: [
      vue(),
      tailwindcss(),
      // Remove only the previous SPA build output (never the Laravel files).
      {
        name: 'clean-spa-output',
        apply: 'build',
        buildStart(): void {
          for (const target of ['assets', 'src', 'index.html']) {
            fs.rmSync(path.join(outDir, target), { recursive: true, force: true });
          }
        },
      },
      // Copies src/assets into the build output so root-relative URLs like
      // "/src/assets/images/..." (e.g. generate_image output) still resolve
      // in production builds. Do not remove.
      {
        name: 'copy-unbundled-src-assets',
        apply: 'build',
        closeBundle(error?: Error): void {
          if (error) {
            return;
          }
          const srcAssets = path.resolve(import.meta.dirname, 'src/assets');
          const outAssets = path.resolve(outDir, 'src/assets');
          if (fs.existsSync(outDir) && fs.existsSync(srcAssets)) {
            fs.cpSync(srcAssets, outAssets, { recursive: true, force: true });
          }
        },
      },
    ],
    resolve: {
      alias: {
        '@': path.resolve(import.meta.dirname, 'src'),
      },
    },
    build: {
      outDir,
      emptyOutDir: false,
    },
    server: {
      // HMR is disabled in AI Studio via DISABLE_HMR env var.
      // Do not modify—file watching is disabled to prevent flickering during agent edits.
      hmr: process.env.DISABLE_HMR !== 'true',
      // Disable file watching when DISABLE_HMR is true to save CPU during agent edits.
      watch: process.env.DISABLE_HMR === 'true' ? null : {},
      proxy: apiTarget
        ? {
            '/api': { target: apiTarget, changeOrigin: true },
            '/sanctum': { target: apiTarget, changeOrigin: true },
          }
        : undefined,
    },
  };
});
