import type { Metadata } from "next";
import { Inter } from "next/font/google";
import "./globals.css";
import { DemoBanner } from "@/components/demo/DemoBanner";
import { WakingBanner } from "@/components/system/WakingBanner";
import { HealthWarmer } from "@/components/system/HealthWarmer";

const inter = Inter({
  subsets: ["latin"],
  variable: "--font-sans",
});

export const metadata: Metadata = {
  title: "MediMind | ENT clinic workflow with AI drafts",
  description: "Reception to junior intake to senior review, SOAP and prescription, with AI drafts a doctor reviews.",
};

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="en">
      <body className={`${inter.variable} font-sans antialiased`}>
        <DemoBanner />
        <WakingBanner />
        <HealthWarmer />
        {children}
      </body>
    </html>
  );
}
