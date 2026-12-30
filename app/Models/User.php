<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Cashier\Billable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasFactory, Notifiable, Billable, HasApiTokens;

    /**
     * User type constants
     */
    const TYPE_EXPAT = 'expat';
    const TYPE_BUSINESS = 'business';
    const TYPE_SHOPPER = 'shopper';

    const ROLE_CUSTOMER = 'customer';
    const ROLE_ADMIN = 'admin';
    const ROLE_EMPLOYEE = 'employee';

    // Sub-team for employees. Only meaningful when role=employee.
    const TEAM_WAREHOUSE = 'warehouse';
    const TEAM_SHOPPING  = 'shopping';

    // Where a warehouse employee scans: San Diego (packages arriving from US carriers) or Tijuana
    // (the same packages arriving across the border). Null = San Diego.
    const LOCATION_SAN_DIEGO = 'san_diego';
    const LOCATION_TIJUANA   = 'tijuana';
    const LOCATIONS = [self::LOCATION_SAN_DIEGO, self::LOCATION_TIJUANA];

    // The published Terms of Service version (its publication date). A new account records the version it
    // accepted; bump this when /terms-of-service changes materially.
    const TERMS_VERSION = '2026-10-13';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'password_set',
        'phone',
        'preferred_language',
        'street',
        'exterior_number',
        'interior_number',
        'colonia',
        'municipio',
        'estado',
        'postal_code',
        'full_address',
        'google_maps_link',
        'provider',
        'role',
        'team',
        'warehouse_location',
        'terms_accepted_at',
        'terms_version',
        'user_type',
        'registration_source',
        'form_1583_completed_at',
        'stripe_shopping_id',
        'shopping_profile',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'sees_all_warehouses', // the app reads it from /user; no other answer changes for it
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'registration_source' => 'array', // Automatically cast JSON to array
            'form_1583_completed_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'shopping_profile' => 'array',
            'sees_all_warehouses' => 'boolean', // not fillable: set by hand, never from a form
            'shopper_extension_installed_at' => 'datetime',
            'shopper_extension_last_seen_at' => 'datetime',
        ];
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class)->orderByDesc('last_message_at')->orderByDesc('id');
    }

    /**
     * Get all available user types
     */
    public static function getUserTypes(): array
    {
        return [
            self::TYPE_EXPAT => [
                'label' => 'Expat',
                'description' => 'Foreign nationals living in Mexico',
                'icon' => 'globe',
            ],
            self::TYPE_BUSINESS => [
                'label' => 'Business',
                'description' => 'Companies needing B2B solutions',
                'icon' => 'briefcase',
            ],
            self::TYPE_SHOPPER => [
                'label' => 'Online Shopper',
                'description' => 'Shop from US/international online stores',
                'icon' => 'shopping-cart',
            ],
        ];
    }

    /**
     * Check if user is an expat
     */
    public function isExpat(): bool
    {
        return $this->user_type === self::TYPE_EXPAT;
    }

    /**
     * Check if user is a business
     */
    public function isBusiness(): bool
    {
        return $this->user_type === self::TYPE_BUSINESS;
    }

    /**
     * Check if user is a shopper
     */
    public function isShopper(): bool
    {
        return $this->user_type === self::TYPE_SHOPPER;
    }

    /**
     * Get the user type label
     */
    public function getUserTypeLabel(): string
    {
        $types = self::getUserTypes();
        return $types[$this->user_type]['label'] ?? 'Unknown';
    }

    /**
     * Get registration source as array (handles both JSON and old string format)
     */
    public function getRegistrationSourceData(): array
    {
        if (!$this->registration_source) {
            return [];
        }

        // If it's already an array (cast worked), return it
        if (is_array($this->registration_source)) {
            return $this->registration_source;
        }

        // Try to decode if it's a JSON string
        $decoded = json_decode($this->registration_source, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        // If it's a plain string (old format), wrap it
        return ['source' => $this->registration_source];
    }

    /**
     * Scope for filtering by user type
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('user_type', $type);
    }

    /**
     * Scope for business users
     */
    public function scopeBusinesses($query)
    {
        return $query->where('user_type', self::TYPE_BUSINESS);
    }

    /**
     * Scope for expat users
     */
    public function scopeExpats($query)
    {
        return $query->where('user_type', self::TYPE_EXPAT);
    }

    /**
     * Scope for shopper users
     */
    public function scopeShoppers($query)
    {
        return $query->where('user_type', self::TYPE_SHOPPER);
    }

    /**
     * Get the user's orders.
     */
    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get active orders (not delivered or cancelled)
     */
    public function activeOrders()
    {
        return $this->orders()->whereNotIn('status', ['delivered', 'cancelled', 'paid']);
    }

    /**
     * Get orders that are collecting items
     */
    public function collectingOrders()
    {
        return $this->orders()->where('status', 'collecting');
    }

    /**
     * Check if user is admin
     */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isEmployee(): bool
    {
        return $this->role === 'employee';
    }

    public function isWarehouseEmployee(): bool
    {
        return $this->isEmployee() && $this->team === self::TEAM_WAREHOUSE;
    }

    public function isShoppingEmployee(): bool
    {
        return $this->isEmployee() && $this->team === self::TEAM_SHOPPING;
    }

    /**
     * Can manage the storefront + fulfill purchase requests.
     * Admin sees everything; shopping employees see their slice.
     */
    public function canManageShopping(): bool
    {
        return $this->isAdmin() || $this->isShoppingEmployee();
    }

    /**
     * Warehouse namespace access. Mirrors canManageShopping(): admins have
     * full visibility everywhere, so they pass here too — Alex works the
     * warehouse queue himself, and Jarvis reaches it with an admin token.
     * Without this the /employee/* routes 403 for the very account that owns
     * the business.
     */
    /** The warehouse this employee scans at (San Diego unless set to Tijuana). */
    public function warehouseLocation(): string
    {
        return $this->warehouse_location ?: self::LOCATION_SAN_DIEGO;
    }

    /** He oversees both warehouses (Alex, 2026-12-29). A mark on one warehouse employee; everybody else is kept to their own. */
    public function seesAllWarehouses(): bool
    {
        return $this->isWarehouseEmployee() && (bool) $this->sees_all_warehouses;
    }

    /** The one warehouse this person is kept to. Null: nobody keeps them to one (admins, and who sees both). */
    public function onlyWarehouse(): ?string
    {
        return $this->isWarehouseEmployee() && ! $this->seesAllWarehouses() ? $this->warehouseLocation() : null;
    }

    public function canManageWarehouse(): bool
    {
        return $this->isAdmin() || $this->isWarehouseEmployee();
    }

    /**
     * Get the user's full address as array
     */
    /** Phones are stored in E.164 (2026-12-08: a 10-digit MX number silently blocked arrival WhatsApps): +52XXXXXXXXXX. */
    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = \App\Services\CustomerNameMatch::normalizePhone($value);
    }

    public function getAddressAttribute(): array
    {
        return [
            'street' => $this->street,
            'exterior_number' => $this->exterior_number,
            'interior_number' => $this->interior_number,
            'colonia' => $this->colonia,
            'municipio' => $this->municipio,
            'estado' => $this->estado,
            'postal_code' => $this->postal_code,
            'google_maps_link' => $this->google_maps_link,
        ];
    }

    /**
     * Check if user has complete address
     */
    public function hasCompleteAddress(): bool
    {
        return $this->street &&
               $this->exterior_number &&
               $this->colonia &&
               $this->municipio &&
               $this->estado &&
               $this->postal_code;
    }

    /**
     * Get the user's affiliate account (if they are an affiliate).
     */
    public function affiliate()
    {
        return $this->hasOne(Affiliate::class);
    }

    /**
     * Get the affiliate referral for this user (if they were referred by an affiliate).
     */
    public function affiliateReferral()
    {
        return $this->hasOne(AffiliateReferral::class);
    }

    /**
     * Check if user is an affiliate.
     */
    public function isAffiliate(): bool
    {
        return $this->affiliate()->exists();
    }

    /**
     * Check if user was referred by an affiliate.
     */
    public function wasReferred(): bool
    {
        return $this->affiliateReferral()->exists();
    }

    /**
     * Customer ID in the SHOPPING Stripe account (separate from $stripe_id
     * which lives on the main account via Cashier).
     *
     * Lazily creates the customer on the shopping account the first time
     * we need to invoice this user there, then caches the ID on the row.
     */
    public function stripeShoppingCustomerId(): string
    {
        if ($this->stripe_shopping_id) {
            return $this->stripe_shopping_id;
        }

        $stripe = \App\Services\StripeAccount::shopping();
        $customer = $stripe->customers->create([
            'email'    => $this->email,
            'name'     => $this->name,
            'phone'    => $this->phone,
            'metadata' => ['user_id' => (string) $this->id],
        ]);

        $this->update(['stripe_shopping_id' => $customer->id]);
        return $customer->id;
    }
}