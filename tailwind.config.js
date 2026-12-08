/** @type {import('tailwindcss').Config} */
export default {
  content: [
    "./resources/**/*.blade.php",
    "./resources/**/*.js",
    "./resources/**/*.vue",
  ],
  theme: {
    extend: {
      fontFamily: {
        sans: ['"Plus Jakarta Sans"', 'Inter', 'system-ui', '-apple-system', 'sans-serif'],
      },
      colors: {
        // Palet Resmi SIKOMPETEN BERAU (Emerald Deep Green + Teal Ocean)
        brand: {
          50: '#f0fdf7',
          100: '#dcfce9',
          200: '#bbf7d2',
          300: '#86efad',
          400: '#4ade80',
          500: '#22c55e',
          600: '#16a34a',
          700: '#1f6e3a',
          800: '#26572a', // SIKOMPETEN Primary Green (#26572A)
          900: '#1c4220',
          950: '#0e2411',
        },
        berau: {
          green: '#26572A', // Hijau Hutan Khas Lambang Berau / SIKOMPETEN
          teal: '#309194',  // Teal Pesisir & Maritim Berau
          navy: '#0F4C6D',  // Biru Bahari Berau
          gold: '#FFD030',  // Kuning Emas Aksen
          light: '#f2f9f5',
        },
        surface: {
          light: '#f8fafc',
          card: '#ffffff',
          border: '#e2e8f0',
        }
      },
      boxShadow: {
        'v0': '0 1px 2px 0 rgba(0, 0, 0, 0.05)',
        'v0-card': '0 1px 3px 0 rgba(0, 0, 0, 0.04), 0 1px 2px -1px rgba(0, 0, 0, 0.04)',
        'v0-hover': '0 10px 25px -5px rgba(38, 87, 42, 0.12), 0 8px 10px -6px rgba(48, 145, 148, 0.08)',
      }
    },
  },
  plugins: [],
}
