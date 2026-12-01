"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import type { ProfessionalFull } from "@/lib/types";
import { useApiData } from "./useApiData";
import styles from "./nav.module.css";

const LINKS = [
  { href: "/dashboard", label: "Agenda" },
  { href: "/dashboard/services", label: "Services" },
  { href: "/dashboard/hours", label: "Horaires" },
  { href: "/dashboard/account", label: "Compte" },
];

export default function Nav({ token, onLoggedOut }: { token: string; onLoggedOut: () => void }) {
  const pathname = usePathname();
  // Le lien d'administration n'apparaît que pour les administrateurs (is_admin renvoyé par /me).
  const me = useApiData<ProfessionalFull>("me", token, onLoggedOut);
  const links = me.data?.is_admin ? [...LINKS, { href: "/dashboard/admin", label: "Admin" }] : LINKS;

  return (
    <nav className={styles.nav} aria-label="Espace professionnel">
      <ul className={styles.links}>
        {links.map((link) => (
          <li key={link.href}>
            <Link href={link.href} className={styles.link} aria-current={pathname === link.href ? "page" : undefined}>
              {link.label}
            </Link>
          </li>
        ))}
      </ul>
    </nav>
  );
}
