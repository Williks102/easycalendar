"use client";

import QRCode from "qrcode";
import { useEffect, useState, useSyncExternalStore } from "react";

/** Lien public de réservation et son QR code (à imprimer ou partager sur WhatsApp, Instagram…). */
export default function ShareLink({ slug }: { slug: string }) {
  // Origine du site : vide côté serveur, lue dans le navigateur ensuite.
  const origin = useSyncExternalStore(
    () => () => {},
    () => process.env.NEXT_PUBLIC_SITE_URL?.replace(/\/+$/, "") ?? window.location.origin,
    () => "",
  );
  const url = origin ? `${origin}/${slug}` : "";
  const [qr, setQr] = useState<{ url: string; image: string } | null>(null);
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    if (!url) return;
    let cancelled = false;
    QRCode.toDataURL(url, { width: 480, margin: 2, errorCorrectionLevel: "M" })
      .then((image) => !cancelled && setQr({ url, image }))
      .catch(() => !cancelled && setQr(null));
    return () => {
      cancelled = true;
    };
  }, [url]);
  const image = qr?.url === url ? qr.image : null;

  async function copy() {
    try {
      await navigator.clipboard.writeText(url);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopied(false);
    }
  }

  return (
    <section aria-labelledby="share-title" className="card">
      <h2 id="share-title">Votre page de réservation</h2>
      <p>
        <a href={`/${slug}`}>{url || `/${slug}`}</a>
      </p>
      <p>
        <button type="button" className="button buttonSecondary" onClick={copy}>
          {copied ? "Lien copié" : "Copier le lien"}
        </button>
      </p>
      {image && (
        <>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={image} alt={`QR code de la page de réservation ${url}`} width={200} height={200} />
          <p>
            <a className="button buttonSecondary" href={image} download={`qr-${slug}.png`}>
              Télécharger le QR code
            </a>
          </p>
        </>
      )}
    </section>
  );
}
