<?php
// LOCATION: app/Support/Programmes/ProgrammeCatalog.php
//
// The ONLY place the five programme identifiers and the benefits ADVERTISED on the supplied flyers are listed. These are display facts copied
// from the flyers: no amounts, thresholds, eligibility rules or guarantees exist here. Registration windows are NOT here (see programme_settings).

namespace App\Support\Programmes;

class ProgrammeCatalog
{
    public const KIDS      = 'kids_future';
    public const FAMILY    = 'family_benefits';
    public const BUSINESS  = 'business_benefits';
    public const EDUCATION = 'education_scholarship';
    public const HEALTH    = 'healthcare_support';

    public const REFERENCE_PREFIX = [
        self::KIDS => 'KFP', self::FAMILY => 'FBP', self::BUSINESS => 'BBP', self::EDUCATION => 'ESP', self::HEALTH => 'HSP',
    ];

    public static function keys(): array { return array_keys(self::all()); }

    public static function exists(?string $key): bool { return $key !== null && array_key_exists($key, self::all()); }

    public static function get(string $key): ?array { return self::all()[$key] ?? null; }

    /** @return array<string, array{title:string, label:string, flyer:string, benefits:array<string,string>, investment?:array, closes?:string}> */
    public static function all(): array
    {
        $label = '2027 Programme — Special Benefits Initiative';
        return [
            // 2027 flyer (3 Dec 2026): ranked investors + public (Management), investment $100 – $6,000, registration 1 – 10 Dec 2026.
            self::KIDS => ['title' => 'SSI Kids Future Project', 'label' => $label, 'flyer' => '/programmes/kids_future.jpg', 'benefits' => [
                'educational_support' => 'Educational Support and Learning Resources', 'school_materials' => 'School Materials Assistance',
                'academic_rewards' => 'Academic Rewards', 'and_more' => 'More Opportunities for a Brighter Future'],
                'investment' => ['min' => 100, 'max' => 6000, 'currency' => 'USD'], 'closes' => '2026-12-10 23:59:59'],
            self::FAMILY => ['title' => 'SSI Family Benefits Project', 'label' => $label, 'flyer' => '/programmes/family_benefits.jpg', 'benefits' => [
                'grocery_support' => 'Grocery Support', 'family_welfare_packages' => 'Family Welfare Packages', 'household_essentials' => 'Household Essentials',
                'family_health_vouchers' => 'Family Health-Service Vouchers', 'seasonal_assistance' => 'Special Seasonal Assistance']],
            self::BUSINESS => ['title' => 'SSI Business Benefits Project', 'label' => $label, 'flyer' => '/programmes/business_benefits.jpg', 'benefits' => [
                'business_growth' => 'Business Growth Support', 'marketing_credits' => 'Marketing & Advertising Credits',
                'business_training' => 'Business Development Training', 'branding_support' => 'Branding Support', 'equipment_assistance' => 'Business Equipment Assistance'],
                'investment' => ['min' => 100, 'max' => 6000, 'currency' => 'USD'], 'closes' => '2026-12-10 23:59:59'],
            self::EDUCATION => ['title' => 'SSI Education & Scholarship Project', 'label' => $label, 'flyer' => '/programmes/education_scholarship.jpg', 'benefits' => [
                'tuition_assistance' => 'Tuition Assistance', 'online_learning' => 'Online Learning Resources', 'professional_courses' => 'Professional Courses & Training',
                'scholarships' => 'Scholarship Opportunities', 'certification_sponsorship' => 'Certification Sponsorship']],
            self::HEALTH => ['title' => 'SSI Healthcare Support Project', 'label' => $label, 'flyer' => '/programmes/healthcare_support.jpg', 'benefits' => [
                'medical_assistance' => 'Medical Assistance Grants', 'screening_vouchers' => 'Health Screening Vouchers', 'insurance_support' => 'Health Insurance Support',
                'family_medical_support' => 'Family Medical Support', 'wellness_care' => 'Wellness & Preventive Care']],
        ];
    }
}
