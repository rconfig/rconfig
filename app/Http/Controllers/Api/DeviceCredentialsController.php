<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreDeviceCredentialsRequest;
use App\Models\Device;
use App\Models\DeviceCredentials;
use App\Traits\MaskableCredentials;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\QueryBuilder;

class DeviceCredentialsController extends ApiBaseController
{
    use MaskableCredentials;

    /**
     * Credential set fields masked when MASK_DEVICE_CREDENTIALS is enabled.
     *
     * @var list<string>
     */
    private const MASKABLE_FIELDS = ['cred_username', 'cred_password', 'cred_enable_password'];

    public function __construct(DeviceCredentials $model, $modelname = 'device_credentials')
    {
        $this->model = $model;
        $this->modelname = $modelname;
    }

    public function index(Request $request, $searchCols = null, $relationship = null, $withCount = null)
    {
        $credentials = $this->paginateCredentials($request);
        $credentials->getCollection()->each(fn (DeviceCredentials $credential) => $this->maskCredentialSetIfEnabled($credential));

        return response()->json($credentials);
    }

    /**
     * Build the paginated credential listing shared by the internal and external APIs.
     *
     * Kept separate from index() so the external REST API can mask secrets on the way out
     * without duplicating the query definition.
     *
     * @return LengthAwarePaginator<int, DeviceCredentials>
     */
    protected function paginateCredentials(Request $request): LengthAwarePaginator
    {
        $credentials = QueryBuilder::for(DeviceCredentials::class)
            ->with('device')
            ->allowedFilters(...['cred_name'])
            ->defaultSort('-id')
            ->allowedSorts(...['id', 'cred_name'])
            ->paginate((int) $request->perPage);

        $credentials->getCollection()->each(fn (DeviceCredentials $credential) => $credential->device->makeHidden(Device::CREDENTIAL_ATTRIBUTES));

        return $credentials;
    }

    public function store(StoreDeviceCredentialsRequest $request)
    {
        return parent::storeResource($request->toDTO()->toArray());
    }

    public function show($id, $relationship = null, $withCount = null)
    {
        $credential = parent::show($id, ['device']);
        $credential->device->makeHidden(Device::CREDENTIAL_ATTRIBUTES);

        return $this->maskCredentialSetIfEnabled($credential);
    }

    public function update($id, StoreDeviceCredentialsRequest $request)
    {
        if ($request->cred_password === false) {
            $request->cred_password = null;
        }

        if ($request->cred_enable_password === false) {
            $request->cred_enable_password = null;
        }

        $inputArray = $this->keepStoredValuesForMaskedInput($id, $request->toDTO()->toArray());

        return parent::updateResource($id, $inputArray);
    }

    /**
     * Mask the credential set's username and passwords when MASK_DEVICE_CREDENTIALS is on.
     *
     * The masked values are only set on the model for the response; it is never saved.
     */
    private function maskCredentialSetIfEnabled(DeviceCredentials $credential): DeviceCredentials
    {
        if (! config('rConfig.mask_device_credentials')) {
            return $credential;
        }

        foreach (self::MASKABLE_FIELDS as $field) {
            $value = $credential->{$field};

            if (is_string($value) && $value !== '') {
                $credential->{$field} = $this->mask($value);
            }
        }

        return $credential;
    }

    /**
     * Drop a submitted field that is just the masked form of the stored value.
     *
     * With masking on, the edit form receives masked values. Saving the form unchanged
     * must keep the stored credentials rather than overwrite them with stars.
     *
     * @param  array<string, mixed>  $inputArray
     * @return array<string, mixed>
     */
    private function keepStoredValuesForMaskedInput($id, array $inputArray): array
    {
        if (! config('rConfig.mask_device_credentials')) {
            return $inputArray;
        }

        $stored = DeviceCredentials::findOrFail($id);

        foreach (self::MASKABLE_FIELDS as $field) {
            $storedValue = $stored->{$field};
            $submitted = $inputArray[$field] ?? null;

            if (is_string($storedValue) && $storedValue !== '' && $submitted === $this->mask($storedValue) && $submitted !== $storedValue) {
                unset($inputArray[$field]);
            }
        }

        return $inputArray;
    }

    public function destroy($id, $return = 0)
    {
        try {
            $deviceCredentials = DeviceCredentials::findOrFail($id);
            $deviceCredentials->delete();

            return response()->json(['message' => 'Device credentials deleted successfully.'], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'An unexpected error occurred.',
            ], 500); // For other exceptions, use 500
        }
    }
}
