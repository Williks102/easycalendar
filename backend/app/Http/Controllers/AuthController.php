<?php

namespace App\Http\Controllers;

use App\Models\Professional;
use App\Rules\NotReservedSlug;
use App\Services\Otp\OtpService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const PHONE_RULE = ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'];

    private const SLUG_RULE = ['string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'];

    private function slugRules(): array
    {
        return [...self::SLUG_RULE, new NotReservedSlug];
    }

    public function requestOtp(Request $request, OtpService $otp): JsonResponse
    {
        $data = $request->validate(['phone' => self::PHONE_RULE]);

        $otp->request($data['phone']);

        return response()->json(['message' => 'Code envoyé.'], 202);
    }

    /**
     * Connexion ou inscription : si le numéro n'a pas encore de compte, `name` et `slug`
     * sont obligatoires et le compte est créé. Renvoie un jeton Sanctum.
     *
     * Le code est vérifié avant tout ce qui dépend de l'existence du compte : sans code
     * valide, la réponse est la même pour un numéro inscrit ou non.
     */
    public function verifyOtp(Request $request, OtpService $otp): JsonResponse
    {
        $data = $request->validate([
            'phone' => self::PHONE_RULE,
            'code' => ['required', 'digits:6'],
            'name' => ['sometimes', 'string', 'max:120'],
            'slug' => ['sometimes', ...$this->slugRules()],
            'business_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
        ]);

        return $otp->lock($data['phone'], function () use ($request, $otp, $data) {
            if (! $otp->check($data['phone'], $data['code'])) {
                throw ValidationException::withMessages(['code' => 'Code invalide ou expiré.']);
            }

            $professional = Professional::where('phone', $data['phone'])->first();
            $created = false;

            if (! $professional) {
                // Code non consommé : le client peut corriger name/slug et renvoyer le même code.
                $request->validate([
                    'name' => ['required', 'string', 'max:120'],
                    'slug' => ['required', ...$this->slugRules(), 'unique:professionals,slug'],
                ]);

                [$professional, $created] = $this->register($data);
            }

            $otp->consume($data['phone']);

            if ($professional->status !== 'active') {
                return response()->json(['message' => 'Compte suspendu.'], 403);
            }

            return response()->json([
                'token' => $professional->createToken('api')->plainTextToken,
                'professional' => $professional->fresh(),
            ], $created ? 201 : 200);
        });
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(null, 204);
    }

    /**
     * Crée le compte. Si une requête concurrente a pris le numéro entre-temps, on se
     * connecte à ce compte ; si elle a pris le slug, on renvoie une erreur 422.
     *
     * @return array{0: Professional, 1: bool}
     */
    private function register(array $data): array
    {
        $professional = new Professional(collect($data)->only(['phone', 'name', 'slug', 'business_name'])->all());
        $professional->password_hash = $data['password'] ?? null;

        try {
            // Point de sauvegarde : une violation d'unicité n'invalide pas une transaction englobante.
            DB::transaction(fn () => $professional->save());

            return [$professional, true];
        } catch (UniqueConstraintViolationException) {
            $existing = Professional::where('phone', $data['phone'])->first();
            if ($existing) {
                return [$existing, false];
            }

            throw ValidationException::withMessages(['slug' => 'Cet identifiant est déjà pris.']);
        }
    }
}
