import Link from "next/link";

export default function Home() {
  return (
    <main className="page">
      <h1>EasyCalendar</h1>
      <p>Prise de rendez-vous en ligne, acompte par mobile money et rappels WhatsApp.</p>
      <p>
        <Link href="/dashboard" className="button">
          Espace professionnel
        </Link>
      </p>
    </main>
  );
}
