import { Suspense } from 'react';
import type { Metadata, Viewport } from "next";
import localFont from "next/font/local";
import "./globals.css";
import { AuthProvider } from "./context/AuthContext";
import { CartProvider } from "./context/CartContext";
import { CurrencyProvider } from "./context/CurrencyContext";
import { LanguageProvider } from "./context/LanguageContext";
import Navbar from "./components/Navbar";
import Footer from "./components/Footer";
import WhatsAppButton from "./components/WhatsAppButton";
import MaintenanceWrapper from "./components/MaintenanceWrapper";
import Analytics from "./components/Analytics";
import CookieBanner from "./components/CookieBanner";
import BuildUpdateNotice from "./components/BuildUpdateNotice";
import AffiliateReferralCapture from "./components/AffiliateReferralCapture";

// Las fuentes locales se precargan desde el sitio sin depender de Google durante la compilación.
const inter = localFont({
  src: "./fonts/inter-latin.woff2",
  weight: "100 900",
  display: "swap",
  variable: "--font-inter",
});

const teko = localFont({
  src: "./fonts/teko-latin.woff2",
  weight: "300 700",
  display: "swap",
  variable: "--font-teko",
});

// Material Icons Outlined se sigue sirviendo desde Google Fonts, pero como
// <link> en el <head> (con preconnect) en vez de un @import dentro del CSS.
const MATERIAL_ICONS_HREF = "https://fonts.googleapis.com/icon?family=Material+Icons+Outlined";

export const viewport: Viewport = {
  width: "device-width",
  initialScale: 1,
  // Sin maximumScale: bloquear el pinch-zoom en iOS/Android es una barrera
  // de accesibilidad (WCAG 1.4.4); el zoom por focus en inputs ya se evita
  // con font-size >= 16px en los campos.
};

export const metadata: Metadata = {
  // metadataBase: sin esto, las imágenes relativas de Open Graph no se
  // resuelven a URL absoluta y los crawlers (WhatsApp/Facebook/Twitter) las
  // rechazan. Fija el dominio de producción del sitio estático.
  metadataBase: new URL("https://nakamabordados.com"),
  title: "Nakama Bordados - Streetwear Anime Premium",
  description: "El puente entre la cultura anime y el streetwear de alta gama. Bordados de alta densidad y estampados exclusivos.",
  // Favicons generados a partir del logo del header (public/)
  icons: {
    icon: [
      { url: "/favicon.ico", sizes: "any" },
      { url: "/favicon-32.png", type: "image/png", sizes: "32x32" },
      { url: "/icon-192.png", type: "image/png", sizes: "192x192" },
      { url: "/icon-512.png", type: "image/png", sizes: "512x512" },
    ],
    apple: "/apple-touch-icon.png",
  },
  // Preview al compartir el link (por defecto para TODO el sitio; las páginas
  // que definan su propio openGraph lo sobrescriben, p. ej. el home).
  openGraph: {
    title: "Nakama Bordados - Streetwear Anime Premium",
    description: "El puente entre la cultura anime y el streetwear de alta gama. Bordados de alta densidad y estampados exclusivos.",
    url: "https://nakamabordados.com",
    siteName: "Nakama Bordados",
    images: [
      {
        url: "https://nakamabordados.com/og-banner.png",
        width: 1280,
        height: 720,
        alt: "Nakama Bordados - Bordados, Estampados, Personalizados, Gorras y Parches",
      },
    ],
    locale: "es_MX",
    type: "website",
  },
  twitter: {
    card: "summary_large_image",
    title: "Nakama Bordados - Streetwear Anime Premium",
    description: "El puente entre la cultura anime y el streetwear de alta gama. Bordados de alta densidad y estampados exclusivos.",
    images: ["https://nakamabordados.com/og-banner.png"],
  },
  // Verificación del dominio en Meta Business: genera
  // <meta name="facebook-domain-verification" content="..."> en el <head>.
  verification: {
    other: {
      "facebook-domain-verification": "2xifn06ttl4knzy6phm6cpsj34yypu",
    },
  },
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="es" className={`${inter.variable} ${teko.variable}`}>
      <head>
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
        <link rel="stylesheet" href={MATERIAL_ICONS_HREF} />
      </head>
      <body>
        {/* GA4 + Meta Pixel (headless): mismos IDs que Site Kit y el plugin
            del Pixel en WP. Suspense obligatorio por useSearchParams. */}
        <Suspense fallback={null}>
          <Analytics />
        </Suspense>
        <AuthProvider>
          <LanguageProvider>
            <CurrencyProvider>
              <CartProvider>
                <AffiliateReferralCapture />
                <MaintenanceWrapper>
                  <Suspense fallback={<div style={{ height: "80px", background: "var(--nk-bg-card)" }} />}>
                    <Navbar />
                  </Suspense>
                  <div style={{ minHeight: "calc(100vh - 80px - 350px)" }}>
                    {children}
                  </div>
                  <Footer />
                  <WhatsAppButton />
                  <CookieBanner />
                  <BuildUpdateNotice currentBuildId={process.env.NEXT_PUBLIC_BUILD_ID || "local"} />
                </MaintenanceWrapper>
              </CartProvider>
            </CurrencyProvider>
          </LanguageProvider>
        </AuthProvider>
      </body>
    </html>
  );
}
