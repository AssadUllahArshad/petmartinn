<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Suitability\Contracts;
use App\Domain\Suitability\DecisionService;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\UseCase;
use App\Models\UseCaseEvaluation;
use App\Models\UseCaseMethod;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SuitabilityController extends Controller
{
    public function index(Request $request, DecisionService $service, Contracts $contracts): View
    {
        Gate::authorize('editor');
        $methods = UseCaseMethod::orderBy('id')->get();
        $products = Product::where('isDemo', false)->where('source', '<>', 'AMAZON_MOCK')->orderBy('id')->get(['id', 'title']);
        $cases = UseCase::whereNotNull('decisionModel')->orderBy('id')->get();
        $history = UseCaseEvaluation::orderByDesc('calculatedAt')->limit(30)->get();
        $methodId = is_string($request->query('method')) ? $request->query('method') : null;
        $chosen = $methodId ? $methods->firstWhere('id', $methodId) : $methods->first();
        $selected = is_string($request->query('product')) ? $request->query('product') : '';
        $error = '';
        $previews = [];
        $subject = [];
        $method = null;
        $approval = null;
        try {
            if ($methodId && ! $chosen) {
                throw ValidationException::withMessages(['decision' => 'Unknown method selection']);
            }
            if ($selected && ! $products->contains('id', $selected)) {
                throw ValidationException::withMessages(['decision' => 'Unknown or excluded product selection']);
            }
            $girth = $request->query('girth');
            $unit = $request->query('unit');
            $uncertainty = $request->query('uncertainty');
            if ($girth !== null && (! is_string($girth) || trim($girth) !== '')) {
                if (! is_string($girth) || ! preg_match('/^\d+(?:\.\d+)?$/D', trim($girth))) {
                    throw ValidationException::withMessages(['decision' => 'Enter a positive measured girth with an explicit unit']);
                }
                $subject = ['girth' => (float) trim($girth), 'unit' => $unit];
                if ($uncertainty !== null && $uncertainty !== '') {
                    if (! is_string($uncertainty) || ! preg_match('/^\d+(?:\.\d+)?$/D', trim($uncertainty))) {
                        throw ValidationException::withMessages(['decision' => 'Invalid measurement uncertainty']);
                    }
                    $subject['measurement_uncertainty'] = (float) trim($uncertainty);
                }
            }
            $subject = $contracts->parse('subject', $subject);
            if ($chosen) {
                $method = $contracts->parse('method', $chosen->definition);
                $approval = $service->approval($chosen->id, $chosen->definitionHash);
                $asOf = now()->utc()->format('Y-m-d\TH:i:s.v\Z');
                foreach ($selected ? [$selected] : $products->take(2)->pluck('id')->all() as $id) {
                    $previews[] = $service->preview($chosen->id, $id, $subject, $asOf);
                }
            }
        } catch (ValidationException $e) {
            $error = $e->getMessage();
        }

        return view('admin.suitability', compact('methods', 'products', 'cases', 'history', 'chosen', 'selected', 'method', 'approval', 'subject', 'previews', 'error'));
    }

    public function store(Request $request, DecisionService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize('editor');
        $json = $request->is('api/*');
        if ($json) {
            $parts = parse_url(config('app.url'));
            $origin = ($parts['scheme'] ?? 'http').'://'.($parts['host'] ?? 'localhost').(isset($parts['port']) ? ':'.$parts['port'] : '');
            abort_unless($request->header('Origin') === $origin, 403, 'Invalid request origin');
        }
        abort_if(strlen($request->getContent()) > 64000, 413);
        abort_unless(RateLimiter::attempt('suitability:write:'.auth()->id(), 40, fn () => true, 60), 429);
        try {
            if ($json) {
                try {
                    $object = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR);
                    if (! $object instanceof \stdClass) {
                        throw new \JsonException;
                    }$input = (array) $object;
                } catch (\JsonException) {
                    return response()->json(['error' => 'Invalid JSON body'], 400);
                }
            } else {
                $input = $request->except('_token');
                if (isset($input['subject']) && is_string($input['subject'])) {
                    try {
                        $input['subject'] = json_decode($input['subject'], false, 512, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw ValidationException::withMessages(['decision' => 'Invalid measurement input']);
                    }
                }
            }
            $review = ($input['action'] ?? '') === 'REVIEW_METHOD';
            $allowed = $review ? ['action', 'method_id', 'decision', 'reason'] : ['action', 'method_id', 'product_id', 'subject'];
            if (array_diff(array_keys($input), $allowed)) {
                throw ValidationException::withMessages(['decision' => 'Unexpected decision fields']);
            }
            if (! $review && ! ($input['subject'] ?? null) instanceof \stdClass) {
                throw ValidationException::withMessages(['decision' => 'Subject must be a measurement object']);
            }
            $valid = Validator::make($input, ['action' => 'required|in:SAVE_EVALUATION,REVIEW_METHOD', 'method_id' => 'required|string|max:160', ...($review ? ['decision' => 'required|in:APPROVE,REJECT', 'reason' => 'required|string|min:12|max:2000'] : ['product_id' => 'required|string|max:160', 'subject' => 'present'])])->validate();
            if ($review) {
                Gate::authorize('owner');
                $event = $service->review($valid['method_id'], $valid['decision'], $valid['reason']);
                $result = ['ok' => true, 'review_id' => $event->id];
            } else {
                $row = $service->save($valid['method_id'], $valid['product_id'], $valid['subject']);
                $result = ['ok' => true, 'evaluation_id' => $row->id, 'eligibility' => $row->eligibilityStatus, 'score' => $row->score, 'score_status' => $row->scoreStatus];
            }

            return $json ? response()->json($result) : redirect()->route('admin.suitability', ['method' => $valid['method_id'], 'product' => $valid['product_id'] ?? null])->with('status', 'Private audit event saved. No publication or ranking change.');
        } catch (ValidationException $e) {
            return $json ? response()->json(['error' => $e->getMessage(), 'errors' => $e->errors()], 400) : back()->withErrors($e->errors())->withInput();
        }
    }

    public function replay(string $id, DecisionService $service): View
    {
        Gate::authorize('editor');

        return view('admin.suitability-replay', ['replay' => $service->replay($id), 'id' => $id]);
    }
}
