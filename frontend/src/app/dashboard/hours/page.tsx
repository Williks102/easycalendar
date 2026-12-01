"use client";

import AuthGate from "../AuthGate";
import HoursScreen from "./HoursScreen";

export default function HoursPage() {
  return <AuthGate>{({ token, logout }) => <HoursScreen token={token} onLoggedOut={logout} />}</AuthGate>;
}
