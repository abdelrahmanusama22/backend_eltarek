<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SpecsTranslator
{
    /** @var array<string, array{en: string, ar: string}>|null */
    private static ?array $normalizedPhraseMap = null;

    /** @var array<string, array{en: string, ar: string}>|null */
    private static ?array $normalizedCountryMap = null;

    /** @var array<string, array{en: string, ar: string}> */
    private const COUNTRY_DICTIONARY = [
        'مصر' => ['en' => 'Egypt', 'ar' => 'مصر'],
        'المانيا' => ['en' => 'Germany', 'ar' => 'ألمانيا'],
        'ألمانيا' => ['en' => 'Germany', 'ar' => 'ألمانيا'],
        'الصين' => ['en' => 'China', 'ar' => 'الصين'],
        'اليابان' => ['en' => 'Japan', 'ar' => 'اليابان'],
        'كوريا' => ['en' => 'South Korea', 'ar' => 'كوريا الجنوبية'],
        'كوريا الجنوبية' => ['en' => 'South Korea', 'ar' => 'كوريا الجنوبية'],
        'كوريا الجنوبيه' => ['en' => 'South Korea', 'ar' => 'كوريا الجنوبية'],
        'فرنسا' => ['en' => 'France', 'ar' => 'فرنسا'],
        'المجر' => ['en' => 'Hungary', 'ar' => 'المجر'],
        'اسبانيا' => ['en' => 'Spain', 'ar' => 'إسبانيا'],
        'إسبانيا' => ['en' => 'Spain', 'ar' => 'إسبانيا'],
        'التشيك' => ['en' => 'Czech Republic', 'ar' => 'التشيك'],
        'انجلترا' => ['en' => 'United Kingdom', 'ar' => 'المملكة المتحدة'],
        'بريطانيا' => ['en' => 'United Kingdom', 'ar' => 'المملكة المتحدة'],
        'المملكة المتحدة' => ['en' => 'United Kingdom', 'ar' => 'المملكة المتحدة'],
        'ايطاليا' => ['en' => 'Italy', 'ar' => 'إيطاليا'],
        'إيطاليا' => ['en' => 'Italy', 'ar' => 'إيطاليا'],
        'امريكا' => ['en' => 'United States', 'ar' => 'الولايات المتحدة'],
        'أمريكا' => ['en' => 'United States', 'ar' => 'الولايات المتحدة'],
        'الولايات المتحدة' => ['en' => 'United States', 'ar' => 'الولايات المتحدة'],
        'الهند' => ['en' => 'India', 'ar' => 'الهند'],
        'اندونيسيا' => ['en' => 'Indonesia', 'ar' => 'إندونيسيا'],
        'إندونيسيا' => ['en' => 'Indonesia', 'ar' => 'إندونيسيا'],
        'تايلاند' => ['en' => 'Thailand', 'ar' => 'تايلاند'],
        'تركيا' => ['en' => 'Turkey', 'ar' => 'تركيا'],
        'المغرب' => ['en' => 'Morocco', 'ar' => 'المغرب'],
        'سلوفاكيا' => ['en' => 'Slovakia', 'ar' => 'سلوفاكيا'],
        'رومانيا' => ['en' => 'Romania', 'ar' => 'رومانيا'],
        'بولندا' => ['en' => 'Poland', 'ar' => 'بولندا'],
        'بلجيكا' => ['en' => 'Belgium', 'ar' => 'بلجيكا'],
        'السويد' => ['en' => 'Sweden', 'ar' => 'السويد'],
        'النمسا' => ['en' => 'Austria', 'ar' => 'النمسا'],
        'المكسيك' => ['en' => 'Mexico', 'ar' => 'المكسيك'],
        'البرازيل' => ['en' => 'Brazil', 'ar' => 'البرازيل'],
        'جنوب افريقيا' => ['en' => 'South Africa', 'ar' => 'جنوب أفريقيا'],
        'جنوب أفريقيا' => ['en' => 'South Africa', 'ar' => 'جنوب أفريقيا'],
        'ماليزيا' => ['en' => 'Malaysia', 'ar' => 'ماليزيا'],
        'تايوان' => ['en' => 'Taiwan', 'ar' => 'تايوان'],
        'البرتغال' => ['en' => 'Portugal', 'ar' => 'البرتغال'],
        'germany' => ['en' => 'Germany', 'ar' => 'ألمانيا'],
        'china' => ['en' => 'China', 'ar' => 'الصين'],
        'japan' => ['en' => 'Japan', 'ar' => 'اليابان'],
        'egypt' => ['en' => 'Egypt', 'ar' => 'مصر'],
        'south korea' => ['en' => 'South Korea', 'ar' => 'كوريا الجنوبية'],
        'korea' => ['en' => 'South Korea', 'ar' => 'كوريا الجنوبية'],
        'france' => ['en' => 'France', 'ar' => 'فرنسا'],
        'hungary' => ['en' => 'Hungary', 'ar' => 'المجر'],
        'spain' => ['en' => 'Spain', 'ar' => 'إسبانيا'],
        'czech republic' => ['en' => 'Czech Republic', 'ar' => 'التشيك'],
        'uk' => ['en' => 'United Kingdom', 'ar' => 'المملكة المتحدة'],
        'italy' => ['en' => 'Italy', 'ar' => 'إيطاليا'],
        'usa' => ['en' => 'United States', 'ar' => 'الولايات المتحدة'],
        'india' => ['en' => 'India', 'ar' => 'الهند'],
        'indonesia' => ['en' => 'Indonesia', 'ar' => 'إندونيسيا'],
        'turkey' => ['en' => 'Turkey', 'ar' => 'تركيا'],
        'morocco' => ['en' => 'Morocco', 'ar' => 'المغرب'],
        'slovakia' => ['en' => 'Slovakia', 'ar' => 'سلوفاكيا'],
        'romania' => ['en' => 'Romania', 'ar' => 'رومانيا'],
    ];

    /** @var array<string, array{en: string, ar: string}> */
    private const PHRASE_DICTIONARY = [
        // Booleans / Availability
        'yes' => ['en' => 'Yes', 'ar' => 'نعم'],
        'true' => ['en' => 'Yes', 'ar' => 'نعم'],
        'يوجد' => ['en' => 'Yes', 'ar' => 'نعم'],
        'نعم' => ['en' => 'Yes', 'ar' => 'نعم'],
        'متوفر' => ['en' => 'Yes', 'ar' => 'نعم'],
        'no' => ['en' => 'No', 'ar' => 'لا'],
        'false' => ['en' => 'No', 'ar' => 'لا'],
        'لا يوجد' => ['en' => 'No', 'ar' => 'لا'],
        'لا' => ['en' => 'No', 'ar' => 'لا'],
        'غير متوفر' => ['en' => 'No', 'ar' => 'لا'],

        // AC codes & options
        'auto' => ['en' => 'Dual-Zone Automatic', 'ar' => 'أوتوماتيك ثنائي النطاق'],
        'manual' => ['en' => 'Manual', 'ar' => 'يدوي'],
        'يدوى' => ['en' => 'Manual', 'ar' => 'يدوي'],
        'يدوي' => ['en' => 'Manual', 'ar' => 'يدوي'],
        'dual' => ['en' => 'Dual-Zone + Rear Vents', 'ar' => 'تكييف ثنائي النطاق + مخرج خلفي'],
        'dual zone + مخرج تكيف خلفي' => ['en' => 'Dual-Zone + Rear Vents', 'ar' => 'تكييف ثنائي النطاق + مخرج خلفي'],
        'أوتوماتيك ثنائى النطاق' => ['en' => 'Dual-Zone Automatic', 'ar' => 'أوتوماتيك ثنائي النطاق'],
        'أوتوماتيك ثنائي النطاق' => ['en' => 'Dual-Zone Automatic', 'ar' => 'أوتوماتيك ثنائي النطاق'],

        // Rear camera CPS codes
        'optional' => ['en' => 'Front & Rear Camera', 'ar' => 'كاميرا خلفية وأمامية'],
        'optiona2' => ['en' => 'Rear Camera', 'ar' => 'كاميرا خلفية'],
        'optiona3' => ['en' => '360° Surround Camera', 'ar' => 'كاميرا محيطية 360 درجة'],
        'كاميرا خلفية و كاميرا أمامية' => ['en' => 'Front & Rear Camera', 'ar' => 'كاميرا خلفية وأمامية'],
        'كاميرا خلفية' => ['en' => 'Rear Camera', 'ar' => 'كاميرا خلفية'],
        '360 محيطية' => ['en' => '360° Surround Camera', 'ar' => 'كاميرا محيطية 360 درجة'],

        // Sunroof / Panoramic roof
        'يوجد ( فتحة سقف بانوراما متحركة )' => ['en' => 'Electric Panoramic Sunroof', 'ar' => 'فتحة سقف بانوراما متحركة'],
        'يوجد ( فتحة سقف بانوراما كهرباء )' => ['en' => 'Electric Panoramic Sunroof', 'ar' => 'فتحة سقف بانوراما كهربائية'],
        'يوجد ( سقف بانوراما ثابت )' => ['en' => 'Fixed Panoramic Roof', 'ar' => 'سقف بانوراما ثابت'],
        '(فتحه سقف كهرباء)' => ['en' => 'Electric Sunroof', 'ar' => 'فتحة سقف كهربائية'],
        'سقف قماش' => ['en' => 'Soft Top Roof', 'ar' => 'سقف قماش'],

        // Tinted windows, power windows, parking assist
        'يوجد ( خلفى و خلفى جانبى )' => ['en' => 'Rear & Rear Side', 'ar' => 'خلفي وخلفي جانبي'],
        'يوجد ( خلفى)' => ['en' => 'Rear Only', 'ar' => 'خلفي فقط'],
        'يوجد ( خلفى )' => ['en' => 'Rear Only', 'ar' => 'خلفي فقط'],
        'يوجد ( أمامى و خلفى )' => ['en' => 'Front & Rear', 'ar' => 'أمامي وخلفي'],
        'يوجد ( زجاج كهرباء أمامى )' => ['en' => 'Front Only', 'ar' => 'أمامي فقط'],

        // Lighting
        'ليد اماميه وخلفيه' => ['en' => 'Front & Rear LED', 'ar' => 'ليد أمامية وخلفية'],
        'ليد اماميه و خلفيه' => ['en' => 'Front & Rear LED', 'ar' => 'ليد أمامية وخلفية'],
        'ليد امامي وخلفي' => ['en' => 'Front & Rear LED', 'ar' => 'ليد أمامي وخلفي'],
        'ليد امامي و خلفي' => ['en' => 'Front & Rear LED', 'ar' => 'ليد أمامي وخلفي'],
        'اماميه وخلفيه ليد' => ['en' => 'Front & Rear LED', 'ar' => 'أمامية وخلفية ليد'],
        'اماميه و خلفيه ليد' => ['en' => 'Front & Rear LED', 'ar' => 'أمامية وخلفية ليد'],
        'امامي وخلفي ليد' => ['en' => 'Front & Rear LED', 'ar' => 'أمامي وخلفي ليد'],
        'امامي و خلفي ليد' => ['en' => 'Front & Rear LED', 'ar' => 'أمامي وخلفي ليد'],
        'اضاءه ليد اماميه وخلفيه' => ['en' => 'Front & Rear LED', 'ar' => 'إضاءة ليد أمامية وخلفية'],
        'اضاءه اماميه وخلفيه ليد' => ['en' => 'Front & Rear LED', 'ar' => 'إضاءة أمامية وخلفية ليد'],
        'ليد اماميه' => ['en' => 'Front LED', 'ar' => 'ليد أمامية'],
        'ليد امامي' => ['en' => 'Front LED', 'ar' => 'ليد أمامي'],
        'اماميه ليد' => ['en' => 'Front LED', 'ar' => 'أمامية ليد'],
        'امامي ليد' => ['en' => 'Front LED', 'ar' => 'أمامي ليد'],
        'ليد خلفيه' => ['en' => 'Rear LED', 'ar' => 'ليد خلفية'],
        'ليد خلفي' => ['en' => 'Rear LED', 'ar' => 'ليد خلفي'],
        'خلفيه ليد' => ['en' => 'Rear LED', 'ar' => 'خلفية ليد'],
        'خلفي ليد' => ['en' => 'Rear LED', 'ar' => 'خلفي ليد'],
        'ليد نهاري' => ['en' => 'LED Daytime Running Lights', 'ar' => 'ليد نهاري'],
        'ليد نهاريه' => ['en' => 'LED Daytime Running Lights', 'ar' => 'ليد نهارية'],
        'اضاءه نهاريه ليد' => ['en' => 'LED Daytime Running Lights', 'ar' => 'إضاءة نهارية LED'],
        'اضاءه ليد نهاريه' => ['en' => 'LED Daytime Running Lights', 'ar' => 'إضاءة LED نهارية'],
        'نهاريه ليد' => ['en' => 'LED Daytime Running Lights', 'ar' => 'نهارية LED'],
        'ماتريكس ليد' => ['en' => 'Matrix LED', 'ar' => 'ماتريكس LED'],
        'اضاءه ماتريكس ليد' => ['en' => 'Matrix LED', 'ar' => 'إضاءة ماتريكس LED'],
        'ليد' => ['en' => 'LED', 'ar' => 'LED'],
        'اضاءه ليد' => ['en' => 'LED', 'ar' => 'إضاءة LED'],
        'هالوجين' => ['en' => 'Halogen', 'ar' => 'هالوجين'],
        'هلوجين' => ['en' => 'Halogen', 'ar' => 'هالوجين'],
        'اضاءه هالوجين' => ['en' => 'Halogen', 'ar' => 'إضاءة هالوجين'],
        'زينون' => ['en' => 'Xenon', 'ar' => 'زينون'],
        'اضاءه زينون' => ['en' => 'Xenon', 'ar' => 'إضاءة زينون'],
        'ليزر' => ['en' => 'Laser', 'ar' => 'ليزر'],
        'اضاءه ليزر' => ['en' => 'Laser', 'ar' => 'إضاءة ليزر'],
        'إضاءة أمامية led / إضاءة خلفية led' => ['en' => 'LED Headlights & Taillights', 'ar' => 'إضاءة أمامية وخلفية LED'],
        'إضاءة أمامية زينون / إضاءة خلفية led' => ['en' => 'Xenon Headlights / LED Taillights', 'ar' => 'إضاءة أمامية زينون / خلفية LED'],
        'إضاءة أمامية هالوجين / إضاءة خلفية عادية' => ['en' => 'Halogen Headlights & Standard Taillights', 'ar' => 'إضاءة أمامية هالوجين / خلفية عادية'],
        'إضاءة امامية هالوجين / إضاءة خلفية led' => ['en' => 'Halogen Headlights / LED Taillights', 'ar' => 'إضاءة أمامية هالوجين / خلفية LED'],
        'إضاءة أمامية led' => ['en' => 'LED Headlights', 'ar' => 'إضاءة أمامية LED'],
        'إضاءة أمامية led و إضاءة خلفية عادية' => ['en' => 'LED Headlights / Standard Taillights', 'ar' => 'إضاءة أمامية LED / خلفية عادية'],
        'اضاءة خلفية led' => ['en' => 'LED Taillights', 'ar' => 'إضاءة خلفية LED'],
        'إضاءة أمامية هالوجين' => ['en' => 'Halogen Headlights', 'ar' => 'إضاءة أمامية هالوجين'],
        'إضاءة أمامية زينون' => ['en' => 'Xenon Headlights', 'ar' => 'إضاءة أمامية زينون'],
        'إضاءة أمامية زينون / إضاءة خلفية عادية' => ['en' => 'Xenon Headlights / Standard Taillights', 'ar' => 'إضاءة أمامية زينون / خلفية عادية'],
        'اضاءة عادية' => ['en' => 'Standard Lighting', 'ar' => 'إضاءة عادية'],
        'اضاءة خلفية عادية' => ['en' => 'Standard Taillights', 'ar' => 'إضاءة خلفية عادية'],
        'إضاءة أمامية led / إضاءة نهارية' => ['en' => 'LED Headlights & DRL', 'ar' => 'إضاءة أمامية LED ونهارية'],
        'led بخاصية follow me home' => ['en' => 'LED with Follow Me Home', 'ar' => 'إضاءة LED بخاصية Follow Me Home'],
        'سنسور إضاءه + led' => ['en' => 'Auto LED Headlights', 'ar' => 'إضاءة LED مع حساس إضاءة'],
        'led' => ['en' => 'LED', 'ar' => 'LED'],
        'سنسور إضاءه + تحكم ذكي بالاضاءه العاليه + led' => ['en' => 'Auto LED with Adaptive High Beam', 'ar' => 'إضاءة LED ذكية مع حساس إضاءة'],
        'اضاءة هلوجين' => ['en' => 'Halogen', 'ar' => 'هالوجين'],
        'إضاءة أمامية matrix led hd 50k / إضاءة خلفية led' => ['en' => 'Matrix LED HD Headlights / LED Taillights', 'ar' => 'إضاءة أمامية Matrix LED HD / خلفية LED'],

        // Common Interior & Exterior Terms
        'جلد' => ['en' => 'Leather', 'ar' => 'جلد'],
        'قماش' => ['en' => 'Fabric', 'ar' => 'قماش'],
        'جلد طبيعي' => ['en' => 'Genuine Leather', 'ar' => 'جلد طبيعي'],
        'جلد صناعي' => ['en' => 'Leatherette', 'ar' => 'جلد صناعي'],
        'جلد وقماش' => ['en' => 'Leather & Fabric', 'ar' => 'جلد وقماش'],
        'جلد و قماش' => ['en' => 'Leather & Fabric', 'ar' => 'جلد وقماش'],
        'فتحه سقف' => ['en' => 'Sunroof', 'ar' => 'فتحة سقف'],
        'فتحه سقف بانوراما' => ['en' => 'Panoramic Sunroof', 'ar' => 'فتحة سقف بانوراما'],
        'سقف بانوراما' => ['en' => 'Panoramic Roof', 'ar' => 'سقف بانوراما'],
        'حساسات اماميه وخلفيه' => ['en' => 'Front & Rear Sensors', 'ar' => 'حساسات أمامية وخلفية'],
        'حساسات اماميه و خلفيه' => ['en' => 'Front & Rear Sensors', 'ar' => 'حساسات أمامية وخلفية'],
        'حساسات خلفيه' => ['en' => 'Rear Sensors', 'ar' => 'حساسات خلفية'],
        'حساسات ركن' => ['en' => 'Parking Sensors', 'ar' => 'حساسات ركن'],
        'حساسات ركن خلفيه' => ['en' => 'Rear Parking Sensors', 'ar' => 'حساسات ركن خلفية'],
        'حساسات ركن اماميه وخلفيه' => ['en' => 'Front & Rear Parking Sensors', 'ar' => 'حساسات ركن أمامية وخلفية'],
        'مثبت سرعه' => ['en' => 'Cruise Control', 'ar' => 'مثبت سرعة'],
        'شاحن لاسلكي' => ['en' => 'Wireless Charger', 'ar' => 'شاحن لاسلكي'],
        'مرايات كهرباء' => ['en' => 'Power Mirrors', 'ar' => 'مرايات كهرباء'],
        'مرايات ضم كهرباء' => ['en' => 'Power Folding Mirrors', 'ar' => 'مرايات ضم كهرباء'],
        'دخول بدون مفتاح' => ['en' => 'Keyless Entry', 'ar' => 'دخول بدون مفتاح'],
        'تشغيل بدون مفتاح' => ['en' => 'Keyless Start', 'ar' => 'تشغيل بدون مفتاح'],

        // Audio & Accessories
        'نظام صوتيات bose' => ['en' => 'BOSE Audio System', 'ar' => 'نظام صوتيات BOSE'],
        'شنطه كهربائيه' => ['en' => 'Power Tailgate', 'ar' => 'شنطة كهربائية'],
        'car floor mats' => ['en' => 'Car Floor Mats', 'ar' => 'دواسات أرضية للسيارة'],
        'roadside assist + car floor mats' => ['en' => 'Roadside Assist + Floor Mats', 'ar' => 'مساعدة على الطريق + دواسات أرضية'],
        'roadside assist + car floor mats + apple car play' => ['en' => 'Roadside Assist + Floor Mats + Apple CarPlay', 'ar' => 'مساعدة على الطريق + دواسات أرضية + Apple CarPlay'],

        // Common importers / warranty providers in Egypt
        'غبور مصر' => ['en' => 'GB Auto (Ghabbour)', 'ar' => 'غبور مصر'],
        'منصور' => ['en' => 'Al-Mansour Automotive', 'ar' => 'منصور للسيارات'],
        'الطارق' => ['en' => 'El Tarek Automotive', 'ar' => 'الطارق للسيارات'],
        'الطارق للسيارات' => ['en' => 'El Tarek Automotive', 'ar' => 'الطارق للسيارات'],
        'مانسكو أوتوموتيف' => ['en' => 'Mansco Automotive', 'ar' => 'مانسكو أوتوموتيف'],
        'الشركة المصرية التجارية و أوتوموتيف' => ['en' => 'EATC (Egyptian Automotive & Trading Co.)', 'ar' => 'الشركة المصرية التجارية وأوتوموتيف'],
        'شركه جلوبال اوتو' => ['en' => 'Global Auto', 'ar' => 'جلوبال أوتو'],
        'جولوبال اوتو' => ['en' => 'Global Auto', 'ar' => 'جلوبال أوتو'],
        'نيسان إيجيبت' => ['en' => 'Nissan Egypt', 'ar' => 'نيسان إيجيبت'],
        'تويوتا أيجيبت' => ['en' => 'Toyota Egypt', 'ar' => 'تويوتا إيجيبت'],
        'كيان' => ['en' => 'Kayan Egypt', 'ar' => 'كيان إيجيبت'],
        'كيان ايجيبت' => ['en' => 'Kayan Egypt', 'ar' => 'كيان إيجيبت'],
        'كيان إيجيبت' => ['en' => 'Kayan Egypt', 'ar' => 'كيان إيجيبت'],
        'kayan egypt' => ['en' => 'Kayan Egypt', 'ar' => 'كيان إيجيبت'],
        'القصراوى' => ['en' => 'El Kasrawy Group', 'ar' => 'القصراوي'],
        'المصرية العالمية للسيارات' => ['en' => 'EIM (Egyptian International Motors)', 'ar' => 'المصرية العالمية للسيارات'],
        'المصريه العالميه للسيارات' => ['en' => 'EIM (Egyptian International Motors)', 'ar' => 'المصرية العالمية للسيارات'],
        'الشركة الدولية للتجارة و التسويق' => ['en' => 'EIT (Egyptian International Trading)', 'ar' => 'الشركة الدولية للتجارة والتسويق'],
        'شركة الدولية للتجارة و التسويق' => ['en' => 'EIT (Egyptian International Trading)', 'ar' => 'الشركة الدولية للتجارة والتسويق'],
        'الشركة الدولية للتجارة والتسويق' => ['en' => 'EIT (Egyptian International Trading)', 'ar' => 'الشركة الدولية للتجارة والتسويق'],
        'دايناميكس للتوزيع' => ['en' => 'Dynamics Auto', 'ar' => 'دايناميكس للتوزيع'],
        'مودرن موتورز' => ['en' => 'Modern Motors', 'ar' => 'مودرن موتورز'],
        'سوزوكى مودرن موتورز' => ['en' => 'Modern Motors Suzuki', 'ar' => 'سوزوكي مودرن موتورز'],
        'الكان - اوتو' => ['en' => 'Alkan Auto', 'ar' => 'ألكان أوتو'],
        'نور الدين الشريف' => ['en' => 'Nour El Din El Sherif', 'ar' => 'نور الدين الشريف'],
        'smg' => ['en' => 'SMG Engineering Automotive', 'ar' => 'SMG'],
        'mti automotive' => ['en' => 'MTI Automotive', 'ar' => 'MTI أوتوموتيف'],
    ];

    public function isEmptyPlaceholder(mixed $value, bool $treatZeroAsEmpty = false, bool $treatNoAsEmpty = false): bool
    {
        if ($value === null) {
            return true;
        }

        $clean = Str::squish((string) $value);
        if ($clean === '') {
            return true;
        }

        $lower = Str::lower($clean);
        if (in_array($lower, ['-', '--', '---', 'n/a', 'na', 'null', 'none', 'غير متاح', 'غير معروف'], true)) {
            return true;
        }

        if (str_starts_with($clean, 'اختار ') || str_starts_with($clean, 'اختر ')) {
            return true;
        }

        if ($treatZeroAsEmpty && is_numeric($clean) && (float) $clean <= 0.0) {
            return true;
        }

        if ($treatNoAsEmpty && in_array($lower, ['no', 'لا يوجد', 'لا'], true)) {
            return true;
        }

        return false;
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateBoolean(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value)) {
            return null;
        }

        $lower = Str::lower(Str::squish((string) $value));

        if (in_array($lower, ['yes', 'true', '1', 'يوجد', 'نعم', 'متوفر'], true)) {
            return ['en' => 'Yes', 'ar' => 'نعم'];
        }

        if (in_array($lower, ['no', 'false', '0', 'لا يوجد', 'لا', 'غير متوفر'], true)) {
            return ['en' => 'No', 'ar' => 'لا'];
        }

        return $this->translatePhrase((string) $value);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateTransmission(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value, treatNoAsEmpty: true)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        // Fix known typo in CPS DB ("قل حركة" -> "ناقل حركة")
        $clean = preg_replace('/^قل\s+حركة/u', 'ناقل حركة', $clean) ?? $clean;
        $clean = rtrim($clean, ' -');
        $lower = Str::lower($clean);

        if ($lower === 'cvt' || $lower === 'cvt-x') {
            $label = strtoupper($clean);

            return ['en' => $label, 'ar' => "ناقل حركة {$label}"];
        }

        if (str_contains($lower, 'electric') || str_contains($clean, 'كهرباء')) {
            return ['en' => 'Single-Speed Electric', 'ar' => 'كهربائي - سرعة واحدة'];
        }

        // Arabic patterns: "ناقل حركة مزدوج القابض - 7 سرعات", "أوتوماتيك - 6 سرعات", "يدوي - 5 سرعات", "متغير مستمر - 7 سرعات"
        if (preg_match('/(\d+)\s*سرع/u', $clean, $m)) {
            $speeds = (int) $m[1];
            if (str_contains($clean, 'مزدوج القابض') || str_contains($lower, 'dct')) {
                $wet = str_contains($lower, 'wet') ? ' (Wet)' : '';
                $wetAr = str_contains($lower, 'wet') ? ' (مبلل)' : '';

                return [
                    'en' => "{$speeds}-Speed DCT{$wet}",
                    'ar' => "ناقل حركة مزدوج القابض - {$speeds} سرعات{$wetAr}",
                ];
            }
            if (str_contains($lower, 'dsg')) {
                return [
                    'en' => "{$speeds}-Speed DSG",
                    'ar' => "DSG - {$speeds} سرعات",
                ];
            }
            if (str_contains($clean, 'متغير مستمر') || str_contains($lower, 'cvt')) {
                return [
                    'en' => "{$speeds}-Speed CVT",
                    'ar' => "ناقل حركة متغير مستمر (CVT) - {$speeds} سرعات",
                ];
            }
            if (str_contains($clean, 'يدوي') || str_contains($clean, 'يدوى') || str_contains($lower, 'manual')) {
                return [
                    'en' => "{$speeds}-Speed Manual",
                    'ar' => "يدوي - {$speeds} سرعات",
                ];
            }
            if (
                str_contains($clean, 'أوتوماتيك')
                || str_contains($clean, 'اوتوماتيك')
                || str_contains($clean, 'أتوماتيك')
                || str_contains($clean, 'اتوماتيك')
                || str_contains($lower, 'auto')
            ) {
                return [
                    'en' => "{$speeds}-Speed Automatic",
                    'ar' => "أوتوماتيك - {$speeds} سرعات",
                ];
            }
        }

        // English patterns: "7 SPEED S TRONIC", "8.speed tiptronic", "DCT7 WET", "7- Speed DCT WET", "7 DCT", "DCT 7 Speed"
        if (preg_match('/(\d+)/', $clean, $m)) {
            $speeds = (int) $m[1];
            if (str_contains($lower, 's tronic') || str_contains($lower, 's-tronic')) {
                return ['en' => "{$speeds}-Speed S-Tronic", 'ar' => "S-Tronic - {$speeds} سرعات"];
            }
            if (str_contains($lower, 'tiptronic')) {
                return ['en' => "{$speeds}-Speed Tiptronic", 'ar' => "تيبترونيك - {$speeds} سرعات"];
            }
            if (str_contains($lower, 'dct')) {
                $wet = str_contains($lower, 'wet') ? ' (Wet)' : '';
                $wetAr = str_contains($lower, 'wet') ? ' (مبلل)' : '';

                return [
                    'en' => "{$speeds}-Speed DCT{$wet}",
                    'ar' => "ناقل حركة مزدوج القابض (DCT) - {$speeds} سرعات{$wetAr}",
                ];
            }
            if (str_contains($lower, 'dsg')) {
                return ['en' => "{$speeds}-Speed DSG", 'ar' => "DSG - {$speeds} سرعات"];
            }
            if (str_contains($lower, 'cvt')) {
                return ['en' => "{$speeds}-Speed CVT", 'ar' => "CVT - {$speeds} سرعات"];
            }
            if (str_contains($lower, 'manual') || preg_match('/\bmt\b/i', $clean)) {
                return ['en' => "{$speeds}-Speed Manual", 'ar' => "يدوي - {$speeds} سرعات"];
            }
            if (str_contains($lower, 'auto') || preg_match('/\bat\b/i', $clean)) {
                return ['en' => "{$speeds}-Speed Automatic", 'ar' => "أوتوماتيك - {$speeds} سرعات"];
            }
        }

        return $this->translatePhrase($clean);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateTireType(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value, treatNoAsEmpty: true)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        $lower = Str::lower($clean);

        if (preg_match('/^steel_(\d+)$/', $lower, $m)) {
            return ['en' => "{$m[1]}\" Steel Wheels", 'ar' => "جنوط حديد {$m[1]} بوصة"];
        }
        if (preg_match('/^alloy_(\d+)$/', $lower, $m)) {
            return ['en' => "{$m[1]}\" Alloy Wheels", 'ar' => "جنوط ألومنيوم {$m[1]} بوصة"];
        }
        if (preg_match('/^sports_(\d+)_dual$/', $lower, $m)) {
            return ['en' => "{$m[1]}\" Dual-Tone Sport Wheels", 'ar' => "جنوط رياضية {$m[1]} بوصة لونين"];
        }
        if (preg_match('/^sports_(\d+)$/', $lower, $m)) {
            return ['en' => "{$m[1]}\" Sport Wheels", 'ar' => "جنوط رياضية {$m[1]} بوصة"];
        }

        if (preg_match('/(\d+)/', $clean, $m)) {
            $size = $m[1];
            if (str_contains($clean, 'حديد')) {
                return ['en' => "{$size}\" Steel Wheels", 'ar' => "جنوط حديد {$size} بوصة"];
            }
            if (str_contains($clean, 'الومنيوم') || str_contains($clean, 'ألومنيوم')) {
                return ['en' => "{$size}\" Alloy Wheels", 'ar' => "جنوط ألومنيوم {$size} بوصة"];
            }
            if (str_contains($clean, 'رياض') && str_contains($clean, 'لونين')) {
                return ['en' => "{$size}\" Dual-Tone Sport Wheels", 'ar' => "جنوط رياضية {$size} بوصة لونين"];
            }
            if (str_contains($clean, 'رياض')) {
                return ['en' => "{$size}\" Sport Wheels", 'ar' => "جنوط رياضية {$size} بوصة"];
            }
        }

        return $this->translatePhrase($clean);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateWarrantyDuration(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        if (str_contains($clean, 'بدون ضمان')) {
            return ['en' => 'No Warranty', 'ar' => 'بدون ضمان'];
        }

        $yearWordMap = [
            'سنتين' => 2, 'سنتان' => 2,
            'ثلاث' => 3, 'ثلاثة' => 3,
            'أربع' => 4, 'اربع' => 4, 'أربعة' => 4, 'اربعة' => 4,
            'خمس' => 5, 'خمسة' => 5,
            'ست' => 6, 'ستة' => 6,
            'سبع' => 7, 'سبعة' => 7,
            'ثمان' => 8, 'ثمانية' => 8,
            'عشر' => 10, 'عشرة' => 10,
        ];

        $years = null;
        if (preg_match('/(\d+)\s*سن/u', $clean, $m)) {
            $years = (int) $m[1];
        } else {
            foreach ($yearWordMap as $word => $num) {
                if (str_contains($clean, $word)) {
                    $years = $num;
                    break;
                }
            }
        }

        $kmFormatted = null;
        if (str_contains($clean, 'بدون حد أقصى') || str_contains($clean, 'بدون حد اقصى')) {
            if ($years !== null) {
                return [
                    'en' => "{$years} Years / Unlimited km",
                    'ar' => "{$years} سنوات / بدون حد أقصى للكيلومترات",
                ];
            }
        }

        if (preg_match('/(\d[\d,]*)\s*(ألف|الف)/u', $clean, $m)) {
            $kmNum = (int) str_replace(',', '', $m[1]) * 1000;
            $kmFormatted = number_format($kmNum);
        } elseif (preg_match('/(\d[\d,]{3,})\s*(كم|كيلو|km)/iu', $clean, $m)) {
            $kmNum = (int) str_replace(',', '', $m[1]);
            $kmFormatted = number_format($kmNum);
        }

        if ($years !== null && $kmFormatted !== null) {
            return [
                'en' => "{$years} Years / {$kmFormatted} km",
                'ar' => "{$years} سنوات أو {$kmFormatted} كم",
            ];
        }

        return $this->translatePhrase($clean);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateCountry(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value, treatNoAsEmpty: true)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        $parts = array_values(array_unique(array_filter(array_map(
            static fn (string $p): string => Str::squish($p),
            preg_split('/[\/,،]+/u', $clean) ?: [$clean],
        ))));

        $enParts = [];
        $arParts = [];
        foreach ($parts as $part) {
            $matched = $this->lookupCountry($part);
            if ($matched !== null) {
                $enParts[] = $matched['en'];
                $arParts[] = $matched['ar'];
            } else {
                $translated = $this->translatePhrase($part);
                if ($translated !== null) {
                    $enParts[] = $translated['en'];
                    $arParts[] = $translated['ar'];
                }
            }
        }

        $enParts = array_values(array_unique($enParts));
        $arParts = array_values(array_unique($arParts));

        if (empty($enParts)) {
            return null;
        }

        return [
            'en' => implode(' / ', $enParts),
            'ar' => implode(' / ', $arParts),
        ];
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateScreen(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        $lower = Str::lower($clean);

        if (in_array($lower, ['لا يوجد', 'no'], true)) {
            return ['en' => 'No', 'ar' => 'لا يوجد'];
        }
        if (in_array($lower, ['يوجد', 'yes'], true)) {
            return ['en' => 'Available', 'ar' => 'متوفرة'];
        }

        // Pattern: "شاشة 10.1 بوصة" / "شاشه 12.3 بوصه" / "يوجد (8.4")"
        if (preg_match('/^شاش[ةه]\s*(\d+(?:\.\d+)?)\s*بوص[ةه](?:\s*(.*))?$/u', $clean, $m)) {
            $size = $m[1];
            $extra = trim((string) ($m[2] ?? ''));
            $touch = str_contains($extra, 'لمس') ? ' Touchscreen' : '';
            $touchAr = str_contains($extra, 'لمس') ? ' تعمل باللمس' : '';
            $lcd = str_contains(Str::lower($extra), 'lcd') ? ' LCD' : '';

            return [
                'en' => "{$size}\"{$lcd}{$touch} Display",
                'ar' => "شاشة {$size} بوصة{$lcd}{$touchAr}",
            ];
        }

        if (preg_match('/^يوجد\s*\(\s*(\d+(?:\.\d+)?)"?\s*(تعمل باللمس)?\s*\)$/u', $clean, $m)) {
            $size = $m[1];
            $touch = ! empty($m[2]) ? ' Touchscreen' : '';
            $touchAr = ! empty($m[2]) ? ' تعمل باللمس' : '';

            return [
                'en' => "{$size}\"{$touch} Display",
                'ar' => "شاشة {$size} بوصة{$touchAr}",
            ];
        }

        return $this->translatePhrase($clean);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    public function translateAudio(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value)) {
            return null;
        }

        $clean = Str::squish((string) $value);
        if (preg_match('/(\d+)\s*سماع/u', $clean, $m)) {
            $count = (int) $m[1];

            return [
                'en' => "{$count} Speakers",
                'ar' => "{$count} سماعات",
            ];
        }

        return $this->translatePhrase($clean);
    }

    /**
     * Translate a general phrase using the built-in dictionary first, then optional cached translator fallback.
     *
     * @return array{en: string, ar: string}|null
     */
    public function translatePhrase(mixed $value): ?array
    {
        if ($this->isEmptyPlaceholder($value)) {
            return null;
        }

        $clean = Str::squish((string) $value);

        $phraseMatch = $this->lookupPhrase($clean);
        if ($phraseMatch !== null) {
            return $phraseMatch;
        }

        $countryMatch = $this->lookupCountry($clean);
        if ($countryMatch !== null) {
            return $countryMatch;
        }

        $hasArabic = preg_match('/\p{Arabic}/u', $clean) === 1;
        $hasLatin = preg_match('/[A-Za-z]/', $clean) === 1;

        // Pure numbers/symbols need no translation
        if (! $hasArabic && ! $hasLatin) {
            return ['en' => $clean, 'ar' => $clean];
        }

        if ($hasArabic && ! $hasLatin) {
            $en = $this->fallbackTranslate($clean, 'ar', 'en');

            return ['en' => $en, 'ar' => $clean];
        }

        if ($hasLatin && ! $hasArabic) {
            $ar = $this->fallbackTranslate($clean, 'en', 'ar');

            return ['en' => $clean, 'ar' => $ar];
        }

        // Mixed text: translate in both directions if driver enabled, else keep cleaned string
        return [
            'en' => $this->fallbackTranslate($clean, 'auto', 'en'),
            'ar' => $this->fallbackTranslate($clean, 'auto', 'ar'),
        ];
    }

    /**
     * Normalize Arabic text for reliable dictionary lookups across spelling variations:
     * - أ / إ / آ / ٱ -> ا
     * - ة -> ه
     * - ى -> ي
     * - strip Arabic diacritics & tatweel, lowercase, and collapse spaces
     */
    public function normalizeArabicKey(string $value): string
    {
        $normalized = Str::lower(Str::squish($value));
        $normalized = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $normalized) ?? $normalized;
        $normalized = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $normalized);
        $normalized = str_replace('ة', 'ه', $normalized);
        $normalized = str_replace('ى', 'ي', $normalized);

        return Str::squish($normalized);
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function lookupPhrase(string $value): ?array
    {
        $lower = Str::lower($value);
        if (isset(self::PHRASE_DICTIONARY[$lower])) {
            return self::PHRASE_DICTIONARY[$lower];
        }

        if (self::$normalizedPhraseMap === null) {
            self::$normalizedPhraseMap = [];
            foreach (self::PHRASE_DICTIONARY as $key => $pair) {
                $normKey = $this->normalizeArabicKey($key);
                if (! isset(self::$normalizedPhraseMap[$normKey])) {
                    self::$normalizedPhraseMap[$normKey] = $pair;
                }
            }
        }

        $norm = $this->normalizeArabicKey($value);

        return self::$normalizedPhraseMap[$norm] ?? null;
    }

    /**
     * @return array{en: string, ar: string}|null
     */
    private function lookupCountry(string $value): ?array
    {
        $lower = Str::lower($value);
        if (isset(self::COUNTRY_DICTIONARY[$lower])) {
            return self::COUNTRY_DICTIONARY[$lower];
        }

        if (self::$normalizedCountryMap === null) {
            self::$normalizedCountryMap = [];
            foreach (self::COUNTRY_DICTIONARY as $key => $pair) {
                $normKey = $this->normalizeArabicKey($key);
                if (! isset(self::$normalizedCountryMap[$normKey])) {
                    self::$normalizedCountryMap[$normKey] = $pair;
                }
            }
        }

        $norm = $this->normalizeArabicKey($value);

        return self::$normalizedCountryMap[$norm] ?? null;
    }

    private function fallbackTranslate(string $text, string $sourceLang, string $targetLang): string
    {
        $driver = Str::lower(trim((string) config('services.specs_sync.translator_driver', 'google_free')));

        if ($driver !== 'google_free') {
            return $text;
        }

        $cacheKey = 'specs:translate:v1:'.md5($sourceLang.'|'.$targetLang.'|'.$text);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $timeout = max(1, (int) config('services.specs_sync.translator_timeout', 5));
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->get('https://translate.googleapis.com/translate_a/single', [
                    'client' => 'gtx',
                    'sl' => $sourceLang,
                    'tl' => $targetLang,
                    'dt' => 't',
                    'q' => $text,
                ]);

            if (! $response->successful()) {
                return $text;
            }

            $payload = $response->json();
            if (! is_array($payload) || ! isset($payload[0]) || ! is_array($payload[0])) {
                return $text;
            }

            $translated = '';
            foreach ($payload[0] as $segment) {
                if (is_array($segment) && isset($segment[0]) && is_string($segment[0])) {
                    $translated .= $segment[0];
                }
            }

            $translated = Str::squish($translated);
            if ($translated === '') {
                return $text;
            }

            Cache::forever($cacheKey, $translated);

            return $translated;
        } catch (Throwable $e) {
            Log::debug('SpecsTranslator fallback failed; using original text.', [
                'target' => $targetLang,
                'error' => $e->getMessage(),
            ]);

            return $text;
        }
    }
}
