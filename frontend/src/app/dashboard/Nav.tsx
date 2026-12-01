"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import styles from "./nav.module.css";

const LINKS = [
  { href: "/dashboard", label: "Agenda" },
  { href: "/dashboard/services", label: "Services" },
  { href: "/dashboard/hours", label: "Horaires" },
  { href: "/dashboard/account", label: "Compte" },
];

export default function Nav() {
  const pathname = usePathname();

  return (
    <nav className={styles.nav} aria-label="Espace professionnel">
      <ul className={styles.links}>
        {LINKS.map((link) => (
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
