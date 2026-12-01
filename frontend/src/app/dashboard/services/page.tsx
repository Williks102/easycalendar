"use client";

import AuthGate from "../AuthGate";
import ServicesScreen from "./ServicesScreen";

export default function ServicesPage() {
  return <AuthGate>{({ token, logout }) => <ServicesScreen token={token} onLoggedOut={logout} />}</AuthGate>;
}
